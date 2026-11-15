<?php

namespace App\Knowledge;

use App\Models\AttributeSynonym;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Fact;
use App\Models\FactCheck;
use App\Models\FactEvent;
use App\Publishing\PublicCopy;
use App\Models\FactSource;
use App\Models\Statement;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The cross-check (architecture doc section 6, step 5; docs/KNOWLEDGE.md,
 * part 2), without AI. For one product, the verified statements of the
 * latest copy of each source are grouped by attribute (names made comparable
 * by Attributes), their values compared (units made comparable by Values),
 * and each group becomes one fact:
 *
 * - single: one source says it;
 * - agree: two or more sources say the same;
 * - conflict: sources say different things. The fact shows the value of the
 *   highest-ranked source (CatalogSource::RANKS: the datasheet outranks the
 *   manufacturer's page, which outranks our own page); when sources of the
 *   same rank disagree, the basis is "tie" and a person must decide.
 *
 * Specs are grouped by attribute. Applications, limits, compatibility and
 * other statements are words, not measures: each distinct one is its own fact
 * and two sources saying it make it agree; they never conflict.
 *
 * A product is built again whenever a reading of it ends (Extractor), the
 * company's names change, or the Super Admin presses "Check again". A build
 * replaces the product's draft facts; one that changes nothing writes nothing.
 * What it finds and changes goes into each fact's history (FactEvent); a
 * reviewed fact whose value moves, or whose sources start to disagree, is
 * "changed" and internal again until a person looks at it (FactDesk).
 */
final class CrossCheck
{
    /** Seconds in which a job round starts new products (each takes milliseconds). */
    public const WINDOW = 20;

    public const JOB_TIMEOUT = 50;

    /** Verified statements read for one product at most: a guard, real products have a few hundred. */
    public const MAX_STATEMENTS = 5000;

    /** The window a job round uses (tests set 0 to see one product per round). */
    public static int $window = self::WINDOW;

    /**
     * Ask for the facts of these products to be built again.
     *
     * @param  iterable<int>  $siteIds
     */
    public static function markDue(int $tenant, iterable $siteIds): int
    {
        $ids = [];
        foreach ($siteIds as $id) {
            $ids[(int) $id] = true;
        }
        $now = now();
        foreach (array_chunk(array_keys($ids), 500) as $chunk) {
            DB::table('fact_checks')->upsert(
                array_map(fn ($id) => ['tenant_id' => $tenant, 'site_id' => $id, 'status' => 'due', 'version' => 1, 'created_at' => $now, 'updated_at' => $now], $chunk),
                ['tenant_id', 'site_id'],
                ['status' => 'due', 'version' => DB::raw('`version` + 1'), 'error' => null, 'updated_at' => $now],
            );
        }

        return count($ids);
    }

    /** Every product of the family's current export. */
    public static function markFamily(CatalogFamily $family): int
    {
        if (! $family->current_export_id) {
            return 0;
        }

        return self::markDue($family->tenant_id, CatalogItem::query()->where('tenant_id', $family->tenant_id)
            ->where('catalog_export_id', $family->current_export_id)->distinct()->pluck('site_id'));
    }

    /** Every product of the company with a verified statement (the company's names changed). */
    public static function markCompany(int $tenant): int
    {
        return self::markDue($tenant, Statement::query()->where('tenant_id', $tenant)->where('result', 'verified')->distinct()->pluck('site_id'));
    }

    public static function due(int $tenant): bool
    {
        return FactCheck::query()->where('tenant_id', $tenant)->where('status', 'due')->exists();
    }

    /**
     * Build the facts of a company's due products for WINDOW seconds. Returns
     * true when more are due, so the job queues itself again.
     */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('crosscheck:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false; // another worker has this company; it queues the next round itself
        }
        try {
            $window ??= self::$window;
            $synonyms = AttributeSynonym::map($tenant);
            $start = hrtime(true);
            $after = 0;
            do {
                // In id order, never back: a product asked for again during this round waits for the next.
                $row = FactCheck::query()->where('tenant_id', $tenant)->where('status', 'due')->where('id', '>', $after)->orderBy('id')->first();
                if (! $row) {
                    break;
                }
                self::run($row, $synonyms);
                $after = $row->id;
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::due($tenant);
        } finally {
            $lock->release();
        }
    }

    /**
     * Build one product and record the result. A request made while it was
     * building (a newer version) leaves the row due.
     *
     * @return string done, again or failed
     */
    public static function run(FactCheck $row, array $synonyms): string
    {
        try {
            $result = self::product($row->tenant_id, $row->site_id, $synonyms);
            $saved = FactCheck::query()->where('id', $row->id)->where('version', $row->version)->update([
                'status' => 'done', 'statements' => $result['statements'], 'facts' => $result['facts'], 'conflicts' => $result['conflicts'],
                'error' => null, 'checked_at' => now(), 'updated_at' => now(),
            ]);

            return $saved ? 'done' : 'again';
        } catch (Throwable $e) {
            report($e);
            FactCheck::query()->where('id', $row->id)->where('version', $row->version)->update([
                'status' => 'failed', 'error' => mb_substr('Could not build the facts: '.$e->getMessage(), 0, 255), 'checked_at' => now(), 'updated_at' => now(),
            ]);

            return 'failed';
        }
    }

    /**
     * Build the facts of one product from its verified statements.
     *
     * @param  array<string, string>  $synonyms  AttributeSynonym::map()
     * @return array{statements: int, facts: int, conflicts: int, written: int}
     */
    public static function product(int $tenant, int $siteId, array $synonyms = []): array
    {
        // Verified statements of the latest copy of each source: an older copy's reading is history.
        $rows = DB::table('statements as st')
            ->join('catalog_sources as s', fn ($j) => $j->on('s.id', '=', 'st.catalog_source_id')->on('s.latest_snapshot_id', '=', 'st.catalog_snapshot_id'))
            ->where('st.tenant_id', $tenant)->where('s.tenant_id', $tenant)->where('st.site_id', $siteId)->where('st.result', 'verified')
            ->orderBy('st.id')->limit(self::MAX_STATEMENTS)
            ->get(['st.id', 'st.kind', 'st.attribute', 'st.value', 'st.unit', 'st.catalog_source_id', 's.kind as source_kind']);

        $groups = [];
        foreach ($rows as $row) {
            $key = Attributes::key((string) $row->attribute, $synonyms);
            if ($key === '') {
                continue;
            }
            $kind = array_key_exists($row->kind, Statement::KINDS) ? $row->kind : 'other';
            $read = Values::read((string) $row->value, $row->unit);
            $group = $kind === 'spec' ? "spec\x1F{$key}" : "{$kind}\x1F{$key}\x1F".Values::key($read);
            $groups[$group][] = ['row' => $row, 'read' => $read, 'kind' => $kind, 'key' => $key, 'rank' => CatalogSource::RANKS[$row->source_kind] ?? 0];
        }

        $built = [];
        foreach ($groups as $group => $members) {
            $built[hash('sha256', $group)] = self::build($members);
        }

        $written = self::save($tenant, $siteId, $built);

        return [
            'statements' => $rows->count(),
            'facts' => count($built),
            'conflicts' => count(array_filter($built, fn ($b) => $b['fact']['agreement'] === 'conflict')),
            'written' => $written,
        ];
    }

    /**
     * One fact from the statements of one group.
     *
     * @return array{fact: array<string, mixed>, sources: list<array<string, mixed>>}
     */
    private static function build(array $members): array
    {
        // Highest rank first, then the oldest statement: the first of each value speaks for it.
        usort($members, fn ($a, $b) => [$b['rank'], $a['row']->id] <=> [$a['rank'], $b['row']->id]);
        $values = [];
        foreach ($members as $i => $member) {
            $found = null;
            foreach ($values as $v => $value) {
                if (Values::same($value['read'], $member['read'])) {
                    $found = $v;
                    break;
                }
            }
            if ($found === null) {
                $values[] = $member;
                $found = array_key_last($values);
            }
            $members[$i]['value'] = $found;
        }

        // What each source says: the set of values (a source may give two, such as two frequency bands).
        $says = [];
        $rank = [];
        foreach ($members as $member) {
            $source = $member['row']->catalog_source_id;
            $says[$source][$member['value']] = true;
            $rank[$source] = $member['rank'];
        }
        foreach ($says as $source => $set) {
            ksort($set);
            $says[$source] = implode(',', array_keys($set));
        }

        $count = count($says);
        if (count(array_unique($says)) === 1) {
            $chosen = reset($says);
            [$agreement, $basis] = $count > 1 ? ['agree', 'all'] : ['single', 'only'];
        } else {
            $agreement = 'conflict';
            $top = max($rank);
            $topSays = array_intersect_key($says, array_filter($rank, fn ($r) => $r === $top));
            $votes = array_count_values(array_map('strval', $topSays));
            if (count($votes) === 1) {
                $chosen = array_key_first($votes);
                $basis = 'rank';
            } else {
                // Sources of the same rank disagree: show what most of them say, else the first; a person decides.
                $most = max($votes);
                $chosen = null;
                foreach ($members as $member) {
                    $set = $says[$member['row']->catalog_source_id];
                    if ($member['rank'] === $top && $votes[$set] === $most) {
                        $chosen = $set;
                        break;
                    }
                }
                $basis = 'tie';
            }
        }

        $chosen = array_map('intval', explode(',', (string) $chosen));
        $shown = array_map(fn ($v) => $values[$v], $chosen);
        $first = $shown[0];
        if (count($shown) === 1) {
            $value = (string) $first['row']->value;
            $unit = $first['row']->unit !== null && trim((string) $first['row']->unit) !== '' ? (string) $first['row']->unit : null;
        } else {
            $value = implode('; ', array_map(fn ($m) => trim($m['row']->value.' '.($m['row']->unit ?? '')), $shown));
            $unit = null;
        }

        $sources = array_map(fn ($m) => [
            'statement_id' => (int) $m['row']->id, 'catalog_source_id' => (int) $m['row']->catalog_source_id,
            'source_kind' => (string) $m['row']->source_kind, 'rank' => $m['rank'], 'agrees' => in_array($m['value'], $chosen, true),
        ], $members);
        usort($sources, fn ($a, $b) => $a['statement_id'] <=> $b['statement_id']);

        $fact = [
            'kind' => $first['kind'], 'attribute_key' => $first['key'], 'attribute' => mb_substr((string) $first['row']->attribute, 0, 120),
            'value' => mb_substr($value, 0, 500), 'unit' => $unit !== null ? mb_substr($unit, 0, 40) : null,
            'compared' => array_map(fn ($v) => mb_substr(Values::label($values[$v]['read']), 0, 200), $chosen),
            'agreement' => $agreement, 'basis' => $basis, 'sources' => $count, 'top_rank' => max($rank),
        ];
        $fact['signature'] = hash('sha256', json_encode([$fact, $sources]));

        return ['fact' => $fact, 'sources' => $sources];
    }

    /**
     * Write the product's facts: new ones inserted, changed ones updated (with
     * their sources replaced), unchanged ones left alone. A draft no statement
     * supports any more is deleted; a reviewed one is kept as "no source left".
     *
     * @return int facts written
     */
    private static function save(int $tenant, int $siteId, array $built): int
    {
        return DB::transaction(function () use ($tenant, $siteId, $built) {
            $existing = Fact::query()->where('tenant_id', $tenant)->where('site_id', $siteId)->lockForUpdate()->get()->keyBy('fact_key');
            $wasPublic = $existing->where('visibility', 'public')->pluck('id')->map(fn ($id) => (int) $id)->all();
            $now = now();
            $replace = [];
            $sourceRows = [];
            $events = [];
            $written = 0;

            foreach ($built as $key => $b) {
                $old = $existing[$key] ?? null;
                if ($old && $old->signature === $b['fact']['signature']) {
                    continue;
                }
                if ($old) {
                    $moved = $old->value !== $b['fact']['value'] || $old->unit !== $b['fact']['unit'] || $old->agreement !== $b['fact']['agreement'];
                    $was = self::seen($old->getAttributes());
                    $is = self::seen($b['fact']);
                    $review = [];
                    if ($was !== $is) {
                        // A reviewed fact waits for a person again when what it says moved, or its sources now disagree.
                        $valueMoved = $old->value !== $b['fact']['value'] || $old->unit !== $b['fact']['unit'];
                        $doubt = $old->agreement !== $b['fact']['agreement'] && $b['fact']['agreement'] === 'conflict';
                        if (in_array($old->status, Fact::REVIEWED, true) && ($valueMoved || ($doubt && $old->status !== 'rejected'))) {
                            $review = ['status' => 'changed', 'visibility' => 'internal'];
                        }
                        $events[] = self::event($tenant, $old->id, 'sources_changed', $was + self::review($old->getAttributes(), $review),
                            $is + $review, $now);
                    }
                    $old->forceFill($b['fact'] + $review + ($moved ? ['changed_at' => $now] : []))->save();
                    $replace[] = $old->id;
                    $id = $old->id;
                } else {
                    $id = Fact::query()->forceCreate($b['fact'] + ['tenant_id' => $tenant, 'site_id' => $siteId, 'fact_key' => $key, 'status' => 'draft', 'changed_at' => $now])->id;
                    $events[] = self::event($tenant, $id, 'found', null, self::seen($b['fact']), $now);
                }
                foreach ($b['sources'] as $source) {
                    $sourceRows[] = $source + ['tenant_id' => $tenant, 'fact_id' => $id, 'created_at' => $now];
                }
                $written++;
            }

            $gone = $existing->diffKeys($built);
            $drafts = $gone->where('status', 'draft')->pluck('id')->all();
            $orphaned = $gone->where('status', '!=', 'draft')->where('agreement', '!=', 'none');
            $clear = array_merge($replace, $drafts, $orphaned->pluck('id')->all());
            if ($clear !== []) {
                FactSource::query()->where('tenant_id', $tenant)->whereIn('fact_id', $clear)->delete();
            }
            if ($drafts !== []) {
                // A draft no source supports any more is gone, with its history: nobody decided anything about it.
                FactEvent::query()->where('tenant_id', $tenant)->whereIn('fact_id', $drafts)->delete();
                Fact::query()->where('tenant_id', $tenant)->whereIn('id', $drafts)->delete();
            }
            foreach ($orphaned as $fact) {
                // Approved or corrected and no source left: a person looks again. A rejected one stays rejected.
                $review = in_array($fact->status, Fact::SETTLED, true) ? ['status' => 'changed', 'visibility' => 'internal'] : [];
                $events[] = self::event($tenant, $fact->id, 'sources_gone', self::seen($fact->getAttributes()) + self::review($fact->getAttributes(), $review),
                    ['agreement' => 'none', 'sources' => 0] + $review, $now);
                $fact->forceFill(['agreement' => 'none', 'basis' => 'none', 'sources' => 0, 'changed_at' => $now, 'signature' => hash('sha256', 'none')] + $review)->save();
            }
            foreach (array_chunk($sourceRows, 500) as $chunk) {
                FactSource::query()->insert($chunk);
            }
            foreach (array_chunk($events, 500) as $chunk) {
                FactEvent::query()->insert($chunk);
            }
            // Public facts the sources moved leave the public copy until a person looks again (docs/PUBLISHING.md).
            $public = array_values(array_intersect($wasPublic, array_map('intval', array_merge($replace, $orphaned->pluck('id')->all()))));
            if ($public !== []) {
                PublicCopy::recheck($tenant, $public);
            }

            return $written + count($drafts) + $orphaned->count();
        });
    }

    /** What the history shows of a fact as built: the value with its unit, the agreement, the number of sources. */
    private static function seen(array $fact): array
    {
        return ['value' => Fact::join($fact['value'] ?? null, $fact['unit'] ?? null), 'agreement' => $fact['agreement'] ?? null, 'sources' => (int) ($fact['sources'] ?? 0)];
    }

    /** The review fields as they were, when the build changes them. */
    private static function review(array $fact, array $change): array
    {
        return $change === [] ? [] : ['status' => $fact['status'] ?? null, 'visibility' => $fact['visibility'] ?? null];
    }

    private static function event(int $tenant, int $factId, string $action, ?array $before, ?array $after, $now): array
    {
        return ['tenant_id' => $tenant, 'fact_id' => $factId, 'action' => $action, 'user_id' => null, 'batch' => null,
            'before' => $before === null ? null : json_encode($before), 'after' => $after === null ? null : json_encode($after),
            'reason' => null, 'created_at' => $now];
    }

    /**
     * The facts of a family's current export: counts by agreement, products
     * with facts, and the state of the builds.
     *
     * @return array{agreements: array<string, int>, facts: int, products: int, checks: array<string, int>, checked_at: ?string}
     */
    public static function summary(int $tenant, int $exportId): array
    {
        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $exportId);
        $agreements = Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)
            ->selectRaw('agreement, count(*) as n')->groupBy('agreement')->pluck('n', 'agreement')->map(fn ($n) => (int) $n)->all();
        $checks = FactCheck::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)
            ->selectRaw('status, count(*) as n, max(checked_at) as last')->groupBy('status')->get();

        return [
            'agreements' => $agreements,
            'facts' => array_sum($agreements),
            'products' => Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)->distinct()->count('site_id'),
            'checks' => $checks->mapWithKeys(fn ($r) => [$r->status => (int) $r->n])->all(),
            'checked_at' => $checks->max('last'),
        ];
    }
}
