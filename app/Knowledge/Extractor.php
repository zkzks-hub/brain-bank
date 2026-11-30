<?php

namespace App\Knowledge;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSnapshot;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\SourceText;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reading the sources (architecture doc section 6, steps 3 and 4;
 * docs/KNOWLEDGE.md). A reading is one stored copy of one source, for one
 * product. Its text is made without AI, cut into parts, and each part is one
 * extract_statements request through the AI layer (routing, caps and the
 * ledger apply). Every statement that comes back goes through the quote check
 * before it is kept as verified.
 *
 * Work is done in small steps by ExtractStatements, one company at a time:
 * each step either makes a text or reads one part, and saves its progress, so
 * a stopped worker loses at most the part it was on.
 */
final class Extractor
{
    /**
     * Seconds in which the job starts new steps. The last step may then take
     * AI_BUDGET plus SAVE_ALLOWANCE more, and all of it stays under the job's
     * limit (tests/Feature/StatementsTest.php).
     */
    public const WINDOW = 5;

    /** Seconds one part's AI request may take, retries and fallback included. */
    public const AI_BUDGET = 38;

    /** Seconds allowed for the quote check and saving one part. */
    public const SAVE_ALLOWANCE = 4;

    public const JOB_TIMEOUT = 50;

    /** The window a job round uses (tests set 0 to see one step per round). */
    public static int $window = self::WINDOW;

    /**
     * Queue a reading of the latest copy of every stored source of the
     * family's current export that has none yet. Readings that failed or
     * waited for AI are queued again; done ones are kept.
     *
     * @return array{queued: int, busy: int, read: int, sources: int}
     */
    public static function queueFamily(CatalogFamily $family, ?User $user): array
    {
        $tenant = $family->tenant_id;
        $counts = ['queued' => 0, 'busy' => 0, 'read' => 0, 'sources' => 0];
        if (! $family->current_export_id) {
            return $counts;
        }

        $now = now();
        CatalogSource::query()->where('tenant_id', $tenant)->where('status', 'stored')->whereNotNull('latest_snapshot_id')
            ->whereIn('site_id', CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $family->current_export_id))
            ->orderBy('id')->select(['id', 'site_id', 'latest_snapshot_id'])
            ->chunkById(500, function ($sources) use ($tenant, $user, $now, &$counts) {
                $counts['sources'] += $sources->count();
                $existing = Extraction::query()->where('tenant_id', $tenant)->whereIn('catalog_source_id', $sources->pluck('id'))
                    ->get(['id', 'catalog_source_id', 'catalog_snapshot_id', 'status'])
                    ->keyBy(fn ($e) => $e->catalog_source_id.':'.$e->catalog_snapshot_id);
                $new = [];
                $again = [];
                foreach ($sources as $source) {
                    $reading = $existing[$source->id.':'.$source->latest_snapshot_id] ?? null;
                    match (true) {
                        $reading === null => $new[] = [
                            'tenant_id' => $tenant, 'site_id' => $source->site_id, 'catalog_source_id' => $source->id,
                            'catalog_snapshot_id' => $source->latest_snapshot_id, 'status' => 'queued', 'requested_by' => $user?->id,
                            'created_at' => $now, 'updated_at' => $now,
                        ],
                        in_array($reading->status, ['failed', 'waiting'], true) => $again[] = $reading->id,
                        in_array($reading->status, ['queued', 'running'], true) => $counts['busy']++,
                        default => $counts['read']++,
                    };
                }
                if ($new !== []) {
                    $counts['queued'] += Extraction::query()->insertOrIgnore($new);
                }
                if ($again !== []) {
                    $counts['queued'] += Extraction::query()->where('tenant_id', $tenant)->whereIn('id', $again)->update([
                        'status' => 'queued', 'attempts' => 0, 'next_at' => null, 'error' => null, 'requested_by' => $user?->id, 'updated_at' => $now,
                    ]);
                }
            });

        return $counts;
    }

    /**
     * Do readings of a company for WINDOW seconds. Returns true when more is
     * due, so the job queues itself again. Stops early when AI cannot take the
     * task (no model, or a cap): the others would stop the same way.
     */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('extract:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false; // another worker has this company; it queues the next round itself
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $reading = self::next($tenant);
                if (! $reading) {
                    return false;
                }
                if (self::step($reading) === 'waiting') {
                    return false;
                }
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::next($tenant) !== null;
        } finally {
            $lock->release();
        }
    }

    /**
     * The next reading to work on: one already started first, then the oldest
     * queued that is due. Readings of the products of a family whose reading is
     * stopped are left where they are (pause()); asked before every step, so a
     * stop takes effect once the part being read is saved.
     */
    public static function next(int $tenant): ?Extraction
    {
        $paused = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('reading_paused_at')
            ->whereNotNull('current_export_id')->pluck('current_export_id');

        return Extraction::query()->where('tenant_id', $tenant)->whereIn('status', ['running', 'queued'])
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->when($paused->isNotEmpty(), fn ($q) => $q->whereNotIn('site_id', CatalogItem::query()->select('site_id')
                ->where('tenant_id', $tenant)->whereIn('catalog_export_id', $paused)))
            ->orderByRaw("status = 'running' desc")->orderBy('id')->first();
    }

    /**
     * Stop the reading of a family's sources. Nothing is undone: the part being
     * read when it stops is saved, done readings stay done, and the rest stay
     * queued until resume(). Returns false when it was already stopped.
     */
    public static function pause(CatalogFamily $family, User $user): bool
    {
        $stopped = CatalogFamily::query()->whereKey($family->id)->whereNull('reading_paused_at')
            ->update(['reading_paused_at' => now(), 'reading_paused_by' => $user->id]) === 1;
        $family->refresh();
        if ($stopped) {
            ActivityEntry::record('knowledge.reading_paused', $family->tenant, $family, after: ['family' => $family->name], actor: $user);
        }

        return $stopped;
    }

    /**
     * Let the reading of a family's sources go on from where it stopped: the
     * family is no longer held, then as Read the sources (queueFamily): new
     * sources are queued, failed and waiting readings are tried again.
     * Returns null when it was not stopped.
     *
     * @return array{queued: int, busy: int, read: int, sources: int}|null
     */
    public static function resume(CatalogFamily $family, User $user): ?array
    {
        $resumed = CatalogFamily::query()->whereKey($family->id)->whereNotNull('reading_paused_at')
            ->update(['reading_paused_at' => null, 'reading_paused_by' => null]) === 1;
        $family->refresh();
        if (! $resumed) {
            return null;
        }
        $counts = self::queueFamily($family, $user);
        ActivityEntry::record('knowledge.reading_resumed', $family->tenant, $family, after: $counts + ['family' => $family->name], actor: $user);
        if ($counts['queued'] > 0 || $counts['busy'] > 0) {
            \App\Jobs\ExtractStatements::dispatch($family->tenant_id);
        }

        return $counts;
    }

    /**
     * One step of a reading: make its text, or read its next part.
     *
     * @return string text, part, done, skipped, failed, retry or waiting
     */
    public static function step(Extraction $reading): string
    {
        // A part that never came back (the worker was stopped) counts as a try.
        if ($reading->attempts >= Extraction::ATTEMPTS) {
            return self::fail($reading, 'Stopped '.Extraction::ATTEMPTS.' times while reading'.($reading->parts ? ' part '.($reading->parts_done + 1).' of '.$reading->parts : ' this file').'. The file may be too large or damaged.');
        }
        $reading->forceFill(['status' => 'running', 'attempts' => $reading->attempts + 1, 'started_at' => $reading->started_at ?? now()])->save();

        try {
            $snapshot = CatalogSnapshot::query()->where('tenant_id', $reading->tenant_id)->find($reading->catalog_snapshot_id);
            if (! $snapshot) {
                return self::fail($reading, 'The stored copy of this source is gone.');
            }
            $text = SourceText::query()->where('tenant_id', $reading->tenant_id)->where('sha256', $snapshot->sha256)->first();
            if (! $text) {
                $text = Text::for($snapshot);
                $reading->forceFill(['attempts' => 0])->save();

                return self::afterText($reading, $text) ?? 'text';
            }
            if ($stop = self::afterText($reading, $text)) {
                return $stop;
            }

            return self::readPart($reading, Text::read($text));
        } catch (Throwable $e) {
            report($e);

            return self::retry($reading, 'Unexpected error while reading: '.mb_substr($e->getMessage(), 0, 150), 0.0, null);
        }
    }

    /** A text with nothing to read ends the reading; a good one gets its plan of parts. */
    private static function afterText(Extraction $reading, SourceText $text): ?string
    {
        if ($text->status === 'empty') {
            $reading->forceFill(['status' => 'skipped', 'error' => $text->error, 'parts' => 0, 'attempts' => 0, 'finished_at' => now()])->save();
            self::ended($reading);

            return 'skipped';
        }
        if ($text->status !== 'ok') {
            return self::fail($reading, $text->error ?: 'The file could not be read.');
        }
        if ($reading->plan === null) {
            $product = self::product($reading);
            $full = Text::read($text);
            [$parts, $partial] = Parts::choose($full, Parts::split($full), $product?->sku, (string) $product?->title);
            $reading->forceFill(['plan' => $parts, 'parts' => count($parts), 'partial' => $partial])->save();
            if ($parts === []) {
                $reading->forceFill(['status' => 'skipped', 'error' => 'This file has no readable text.', 'attempts' => 0, 'finished_at' => now()])->save();
                self::ended($reading);

                return 'skipped';
            }
        }

        return null;
    }

    private static function readPart(Extraction $reading, string $full): string
    {
        $index = $reading->parts_done;
        $part = $reading->plan[$index] ?? null;
        if ($part === null) {
            $reading->forceFill(['status' => 'done', 'attempts' => 0, 'finished_at' => now()])->save();
            self::ended($reading);

            return 'done';
        }

        $product = self::product($reading);
        $tenant = Tenant::query()->find($reading->tenant_id);
        $run = app(TaskRunner::class)->run('extract_statements', [
            'product' => self::productLine($product, $reading->site_id),
            'part' => self::partLine($index, (int) $reading->parts, $reading->partial),
            'source' => Parts::text($full, $part),
        ], $tenant, budget: self::AI_BUDGET);

        if (! $run->ok) {
            if (self::aiUnavailable($run)) {
                $reading->forceFill(['status' => 'waiting', 'attempts' => 0, 'error' => mb_substr((string) $run->error, 0, 255),
                    'cost' => (float) $reading->cost + $run->cost(), 'last_run' => $run->run])->save();

                return 'waiting';
            }

            return self::retry($reading, 'Part '.($index + 1).': '.$run->error, $run->cost(), $run->run);
        }

        $prepared = QuoteCheck::prepare($full);
        $seen = Statement::query()->where('tenant_id', $reading->tenant_id)->where('extraction_id', $reading->id)
            ->get(['kind', 'attribute', 'value', 'unit', 'quote'])->map(fn ($s) => self::key($s->toArray()))->flip();
        $rows = [];
        $now = now();
        foreach ($run->data['statements'] ?? [] as $found) {
            $key = self::key($found);
            if (isset($seen[$key])) {
                continue; // the same statement from the overlap of two parts
            }
            $seen[$key] = true;
            $check = QuoteCheck::check($prepared, (string) $found['quote'], (string) $found['value'], $found['unit'] ?? null, (string) $found['attribute']);
            $rows[] = [
                'tenant_id' => $reading->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $reading->site_id,
                'catalog_source_id' => $reading->catalog_source_id, 'catalog_snapshot_id' => $reading->catalog_snapshot_id,
                'part' => $index + 1,
                'kind' => array_key_exists((string) ($found['kind'] ?? ''), Statement::KINDS) ? $found['kind'] : 'other',
                'attribute' => self::fit($found['attribute'], 120), 'value' => self::fit($found['value'], 500),
                'unit' => ($found['unit'] ?? null) === null || trim((string) $found['unit']) === '' ? null : self::fit($found['unit'], 40),
                'quote' => self::fit($found['quote'], 1000),
                'result' => $check['result'], 'match_kind' => $check['match'], 'reason' => $check['reason'],
                'offset' => $check['offset'], 'page' => $check['page'], 'created_at' => $now,
            ];
        }
        $verified = count(array_filter($rows, fn ($r) => $r['result'] === 'verified'));
        $last = $index + 1 >= (int) $reading->parts;

        DB::transaction(function () use ($reading, $rows, $verified, $run, $last, $now) {
            foreach (array_chunk($rows, 100) as $chunk) {
                Statement::query()->insert($chunk);
            }
            $reading->forceFill([
                'parts_done' => $reading->parts_done + 1, 'found' => $reading->found + count($rows), 'verified' => $reading->verified + $verified,
                'dropped' => $reading->dropped + count($rows) - $verified, 'cost' => (float) $reading->cost + $run->cost(), 'last_run' => $run->run,
                'prompt_version' => Tasks::get('extract_statements')['version'], 'attempts' => 0, 'next_at' => null, 'error' => null,
                'status' => $last ? 'done' : 'running', 'finished_at' => $last ? $now : null,
            ])->save();
        });
        if ($last) {
            self::ended($reading);
        }

        return $last ? 'done' : 'part';
    }

    /** No model may take the task, or a cap stopped it: wait until someone fixes that. */
    private static function aiUnavailable(TaskRun $run): bool
    {
        if ($run->capped) {
            return true;
        }

        return $run->calls !== [] && collect($run->calls)->every(fn ($call) => $call->outcome === 'blocked');
    }

    private static function retry(Extraction $reading, string $error, float $cost, ?string $run): string
    {
        $failed = $reading->attempts >= Extraction::ATTEMPTS;
        $reading->forceFill([
            'status' => $failed ? 'failed' : 'queued', 'error' => mb_substr($error, 0, 255), 'cost' => (float) $reading->cost + $cost,
            'last_run' => $run ?? $reading->last_run, 'next_at' => $failed ? null : now()->addMinutes(Extraction::RETRY_MINUTES),
            'finished_at' => $failed ? now() : null,
        ])->save(); // parts already read are kept: the reading goes on from the part that failed
        if ($failed) {
            self::ended($reading);
        }

        return $failed ? 'failed' : 'retry';
    }

    private static function fail(Extraction $reading, string $error): string
    {
        $reading->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 255), 'next_at' => null, 'finished_at' => now()])->save();
        self::ended($reading);

        return 'failed';
    }

    /**
     * A reading ended (read, nothing to read, or failed with the parts it read):
     * the product's facts are built again from what its sources now say.
     */
    private static function ended(Extraction $reading): void
    {
        CrossCheck::markDue($reading->tenant_id, [$reading->site_id]);
    }

    private static function product(Extraction $reading): ?CatalogItem
    {
        return CatalogItem::query()->where('tenant_id', $reading->tenant_id)->where('site_id', $reading->site_id)->orderByDesc('id')->first(['id', 'title', 'sku']);
    }

    private static function productLine(?CatalogItem $product, int $siteId): string
    {
        if (! $product) {
            return "Product #{$siteId}";
        }

        return $product->title.($product->sku ? " (code {$product->sku})" : '');
    }

    private static function partLine(int $index, int $parts, bool $partial): string
    {
        if ($parts <= 1) {
            return 'This is the whole source.';
        }

        return 'This is part '.($index + 1).' of '.$parts.' of the source'
            .($partial ? ' (a long source: only the parts that name the product are sent).' : '.')
            .' Parts overlap a little; list what this part says.';
    }

    private static function key(array $s): string
    {
        return mb_strtolower(implode("\x1F", [$s['attribute'] ?? '', $s['value'] ?? '', $s['unit'] ?? '', $s['quote'] ?? '']));
    }

    private static function fit(mixed $text, int $max): string
    {
        return mb_substr(trim((string) $text), 0, $max);
    }

    /**
     * The family's readings of the latest copy of each stored source: counts
     * by state, statements found, verified and dropped, AI cost, and stored
     * sources with no reading yet.
     *
     * @return array{states: array<string, int>, found: int, verified: int, dropped: int, cost: float, unread: int, sources: int}
     */
    public static function summary(int $tenant, int $exportId): array
    {
        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $exportId);
        $rows = DB::table('extractions as e')
            ->join('catalog_sources as s', fn ($j) => $j->on('s.id', '=', 'e.catalog_source_id')->on('s.latest_snapshot_id', '=', 'e.catalog_snapshot_id'))
            ->where('e.tenant_id', $tenant)->where('s.tenant_id', $tenant)->whereIn('e.site_id', $items)
            ->selectRaw('e.status, count(*) as n, sum(e.found) as found, sum(e.verified) as verified, sum(e.dropped) as dropped, sum(e.cost) as cost')
            ->groupBy('e.status')->get();

        $sources = CatalogSource::query()->where('tenant_id', $tenant)->where('status', 'stored')->whereNotNull('latest_snapshot_id')
            ->whereIn('site_id', $items)->count();
        $read = (int) $rows->sum('n');

        return [
            'states' => $rows->mapWithKeys(fn ($r) => [$r->status => (int) $r->n])->all(),
            'found' => (int) $rows->sum('found'), 'verified' => (int) $rows->sum('verified'), 'dropped' => (int) $rows->sum('dropped'),
            'cost' => round((float) $rows->sum('cost'), 6), 'unread' => max(0, $sources - $read), 'sources' => $sources,
        ];
    }

    /** Log the request and start the work. */
    public static function requested(CatalogFamily $family, array $counts, ?User $user): void
    {
        ActivityEntry::record('knowledge.extraction_requested', $family->tenant, $family, after: $counts + ['family' => $family->name], actor: $user);
        if ($counts['queued'] > 0 || $counts['busy'] > 0) {
            \App\Jobs\ExtractStatements::dispatch($family->tenant_id);
        }
    }
}
