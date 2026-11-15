<?php

namespace App\Publishing;

use App\Jobs\PrepareSiteBatch;
use App\Models\ActivityEntry;
use App\Models\Membership;
use App\Models\SiteBatch;
use App\Models\SiteBatchItem;
use App\Models\SiteConnector;
use App\Models\SiteProduct;
use App\Models\Tenant;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Site sync (docs/SITE-SYNC.md; system plan A13, W1 and W2). The company's
 * site shows the public copy's facts on its product pages. Brain Bank never
 * calls the site: the connector plugin pulls change batches.
 *
 * 1. Prepared by Brain Bank itself whenever the public copy changes (after a
 *    publish batch, a roll back, a withdrawal, and every five minutes), or as
 *    a full batch by a person with W1. A batch names each product whose public
 *    facts differ from what the site shows (SiteProduct): "set" with the whole
 *    new list, or "clear". Products losing facts come first. One batch waits
 *    at a time; a newer one replaces it until the site starts applying.
 * 2. Applied on the site by a person with the plugin (pages of PAGE products).
 *    Each page is checked against the public copy again: a fact no longer
 *    public is never sent, even when it was public when the batch was made.
 * 3. Undone on the site (the latest applied batch, or the one being applied):
 *    each product gets back what it showed before, minus every fact that is
 *    no longer public. The next batch then shows what the company publishes.
 *
 * SiteProduct changes only on the site's own reports (finish), so it always
 * says what the site was last told to show.
 */
final class SiteSync
{
    /** Products in one batch; the rest waits for the next one. */
    public const MAX_PRODUCTS = 2000;

    /** Products in one page the site fetches. */
    public const PAGE = 50;

    public const CHUNK = 500;

    /** A batch the site has been working on this long without a word is shown as stopped. */
    public const STOPPED_HOURS = 24;

    public const MODES = ['apply', 'undo'];

    // ------------------------------------------------------------------ who

    /** The site sync screens: the Super Admin, CEOs, and people who prepare (W1) or apply (W2) change batches. */
    public static function canSee(User $user, ?Tenant $company): bool
    {
        return $company !== null && ($user->managesPeopleIn($company) || $user->holds('W1', $company) || $user->holds('W2', $company));
    }

    public static function canPrepare(User $user, Tenant $company): bool
    {
        return $user->holds('W1', $company);
    }

    /** @return list<int> the company's members who apply change batches on the site (for the bell) */
    public static function appliers(Tenant $company): array
    {
        return Membership::query()->where('tenant_id', $company->id)->where('status', 'active')->get(['user_id', 'level', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('W2'))->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    // ------------------------------------------------------------------ reading

    public static function ready(int $tenant): ?SiteBatch
    {
        return SiteBatch::query()->where('tenant_id', $tenant)->where('status', 'ready')->orderByDesc('number')->first();
    }

    public static function working(int $tenant): ?SiteBatch
    {
        return SiteBatch::query()->where('tenant_id', $tenant)->whereIn('status', SiteBatch::WORKING)->orderByDesc('number')->first();
    }

    /** The batch an undo would take back: the one being applied, else the latest applied one while nothing else runs. */
    public static function undoable(int $tenant): ?SiteBatch
    {
        $working = self::working($tenant);
        if ($working) {
            return $working->status === 'applying' ? $working : null;
        }
        $latest = SiteBatch::query()->where('tenant_id', $tenant)->whereIn('status', ['applied', 'undone'])->orderByDesc('number')->first();

        return $latest?->status === 'applied' ? $latest : null;
    }

    /** What the site shows, by Brain Bank's records: products and facts. */
    public static function shown(int $tenant): array
    {
        $row = SiteProduct::query()->where('tenant_id', $tenant)->where('missing', false)->selectRaw('count(*) as products, coalesce(sum(facts_count), 0) as facts')->first();

        return ['products' => (int) $row?->products, 'facts' => (int) $row?->facts];
    }

    /** A product's list as the site shows it: by fact id, plain values. */
    public static function fact(object|array $row): array
    {
        $row = (object) $row;
        $unit = $row->unit ?? null;

        return ['id' => (int) ($row->fact_id ?? $row->id), 'kind' => (string) $row->kind, 'attribute' => (string) $row->attribute,
            'value' => (string) $row->value, 'unit' => $unit !== null && $unit !== '' ? (string) $unit : null];
    }

    public static function hash(array $facts): string
    {
        return hash('sha256', json_encode(array_values($facts), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Every product of the public copy with its list, in site id order,
     * read in pages so a big catalog is never held at once.
     *
     * @return Generator<int, list<array>> site id => facts by id
     */
    public static function publicLists(int $tenant): Generator
    {
        $site = 0;
        $id = 0;
        $current = null;
        $facts = [];
        do {
            $rows = PublicCopy::db()->table('public_facts')->where('tenant_id', $tenant)
                ->where(fn ($q) => $q->where('site_id', '>', $site)->orWhere(fn ($q) => $q->where('site_id', $site)->where('id', '>', $id)))
                ->orderBy('site_id')->orderBy('id')->limit(2000)
                ->get(['id', 'site_id', 'fact_id', 'kind', 'attribute', 'value', 'unit']);
            foreach ($rows as $row) {
                if ($current !== null && (int) $row->site_id !== $current) {
                    yield $current => self::sorted($facts);
                    $facts = [];
                }
                $current = (int) $row->site_id;
                $facts[] = self::fact($row);
                $site = (int) $row->site_id;
                $id = (int) $row->id;
            }
        } while ($rows->count() === 2000);
        if ($current !== null) {
            yield $current => self::sorted($facts);
        }
    }

    /**
     * The public copy's facts of some products, now.
     *
     * @return array<int, array<int, array>> site id => fact id => fact
     */
    public static function publicNow(int $tenant, array $siteIds): array
    {
        $lists = [];
        foreach (array_chunk(array_values(array_unique($siteIds)), self::CHUNK) as $chunk) {
            PublicCopy::db()->table('public_facts')->where('tenant_id', $tenant)->whereIn('site_id', $chunk)
                ->get(['site_id', 'fact_id', 'kind', 'attribute', 'value', 'unit'])
                ->each(function ($row) use (&$lists) {
                    $lists[(int) $row->site_id][(int) $row->fact_id] = self::fact($row);
                });
        }

        return $lists;
    }

    /** The facts of $facts the public copy still holds exactly so (same product, kind, attribute, value and unit). */
    public static function stillPublic(?array $facts, array $public): array
    {
        return self::sorted(array_values(array_filter((array) $facts, fn ($fact) => is_array($fact)
            && isset($public[(int) ($fact['id'] ?? 0)]) && $public[(int) $fact['id']] === self::fact($fact))));
    }

    /** The facts of $before the site stops showing as they are: no longer in $after, or with another value. */
    public static function leaving(array $before, array $after): array
    {
        $now = [];
        foreach ($after as $fact) {
            $now[(int) ($fact['id'] ?? 0)] = self::fact($fact);
        }

        return array_values(array_filter($before, fn ($fact) => is_array($fact)
            && (! isset($now[(int) ($fact['id'] ?? 0)]) || $now[(int) $fact['id']] !== self::fact($fact))));
    }

    private static function sorted(array $facts): array
    {
        usort($facts, fn ($a, $b) => $a['id'] <=> $b['id']);

        return array_values($facts);
    }

    /**
     * What a batch would hold now: products to clear, then products to set,
     * each by site id; at most MAX_PRODUCTS. A full batch sets every product
     * of the public copy.
     *
     * @return array{items: list<array{site_id: int, action: string, hash: ?string}>, more: int, digest: string}
     */
    public static function diff(int $tenant, bool $full = false): array
    {
        $site = SiteProduct::query()->where('tenant_id', $tenant)->pluck('hash', 'site_id')->all();
        $set = [];
        $seen = [];
        foreach (self::publicLists($tenant) as $siteId => $facts) {
            $hash = self::hash($facts);
            $seen[$siteId] = true;
            if ($full || ($site[$siteId] ?? null) !== $hash) {
                $set[] = ['site_id' => $siteId, 'action' => 'set', 'hash' => $hash];
            }
        }
        $clear = [];
        foreach (array_keys($site) as $siteId) {
            if (! isset($seen[$siteId])) {
                $clear[] = ['site_id' => (int) $siteId, 'action' => 'clear', 'hash' => null];
            }
        }
        usort($clear, fn ($a, $b) => $a['site_id'] <=> $b['site_id']);
        $all = array_merge($clear, $set);
        $items = array_slice($all, 0, self::MAX_PRODUCTS);

        return ['items' => $items, 'more' => count($all) - count($items),
            'digest' => hash('sha256', json_encode([$full, array_map(fn ($i) => [$i['action'], $i['site_id'], $i['hash']], $items)]))];
    }

    // ------------------------------------------------------------------ prepare

    /**
     * Prepare the company's next change batch when the site shows something
     * other than the public copy. Returns the batch waiting for the site (new,
     * or the same one when nothing moved), or null when nothing is to change
     * or the site is working on a batch. With $actor (a person with W1),
     * refusals are said instead.
     */
    public static function prepare(int $tenant, ?User $actor = null, bool $full = false): ?SiteBatch
    {
        return DB::transaction(function () use ($tenant, $actor, $full) {
            $company = Tenant::query()->whereKey($tenant)->lockForUpdate()->first();
            if (! $company || ! SiteConnector::query()->where('tenant_id', $tenant)->exists()) {
                return $actor ? self::fail('The company has no site connection yet.') : null;
            }
            if ($working = SiteBatch::query()->where('tenant_id', $tenant)->whereIn('status', SiteBatch::WORKING)->lockForUpdate()->first()) {
                return $actor ? self::fail("Change batch {$working->number} is being ".($working->status === 'applying' ? 'applied' : 'undone').' on the site. A new one is prepared when it ends.') : null;
            }
            $ready = SiteBatch::query()->where('tenant_id', $tenant)->where('status', 'ready')->lockForUpdate()->orderByDesc('number')->first();
            $full = $full || (bool) $ready?->full;
            $diff = self::diff($tenant, $full);
            if ($diff['items'] === [] && ! $full) {
                if ($ready) {
                    self::replace($ready);
                }

                return $actor ? self::fail('Nothing to change: the site already shows exactly what the public copy holds.') : null;
            }
            if ($ready && $ready->digest === $diff['digest']) {
                return $ready;
            }

            $batch = self::create($company, $diff, $full, $actor, $ready);
            if ($ready) {
                self::replace($ready);
            }

            return $batch;
        });
    }

    private static function create(Tenant $company, array $diff, bool $full, ?User $actor, ?SiteBatch $ready): SiteBatch
    {
        $sets = array_column(array_filter($diff['items'], fn ($i) => $i['action'] === 'set'), 'site_id');
        $before = [];
        foreach (array_chunk(array_column($diff['items'], 'site_id'), self::CHUNK) as $chunk) {
            SiteProduct::query()->where('tenant_id', $company->id)->whereIn('site_id', $chunk)->get(['site_id', 'facts'])
                ->each(function (SiteProduct $product) use (&$before) {
                    $before[$product->site_id] = $product->facts;
                });
        }

        $batch = SiteBatch::query()->forceCreate([
            'tenant_id' => $company->id,
            'number' => (int) SiteBatch::query()->where('tenant_id', $company->id)->max('number') + 1,
            'status' => 'ready', 'full' => $full, 'more' => $diff['more'], 'digest' => $diff['digest'],
            'public_batch' => (int) rescue(fn () => PublicCopy::stats($company->id)?->batch_number, 0, false),
            'prepared_by' => $actor?->id,
        ]);

        $facts = $removed = 0;
        $clears = 0;
        foreach (array_chunk($diff['items'], self::CHUNK) as $chunk) {
            $lists = self::publicNow($company->id, array_column(array_filter($chunk, fn ($i) => $i['action'] === 'set'), 'site_id'));
            $rows = [];
            foreach ($chunk as $item) {
                $after = $item['action'] === 'set' ? self::sorted(array_values($lists[$item['site_id']] ?? [])) : null;
                $was = $before[$item['site_id']] ?? null;
                $removed += count(self::leaving((array) $was, $after ?? []));
                $facts += count($after ?? []);
                $clears += $item['action'] === 'clear' ? 1 : 0;
                $rows[] = ['tenant_id' => $company->id, 'site_batch_id' => $batch->id, 'site_id' => $item['site_id'], 'action' => $item['action'],
                    'facts' => $after !== null ? json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
                    'before' => $was !== null ? json_encode($was, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null];
            }
            SiteBatchItem::query()->insert($rows);
        }
        $batch->forceFill(['products_set' => count($sets), 'products_cleared' => $clears, 'facts' => $facts, 'facts_removed' => $removed])->save();
        ActivityEntry::record('sync.batch_ready', $company, $batch, after: array_filter(self::counts($batch) + [
            'full' => $full ?: null, 'replaces' => $ready?->number, 'more' => $batch->more ?: null,
        ], fn ($v) => $v !== null), actor: $actor, kind: $actor ? null : 'system');

        return $batch;
    }

    /** A batch the site has not started is replaced by a newer one (or by nothing, when nothing is left to change). */
    private static function replace(SiteBatch $old): void
    {
        $old->forceFill(['status' => 'replaced'])->save();
    }

    // ------------------------------------------------------------------ the site's side (connector)

    /** The site starts applying or undoing a batch; starting again resumes. */
    public static function start(SiteConnector $connector, int $number, string $mode, ?string $siteUser, ?string $version): SiteBatch
    {
        $tenant = (int) $connector->tenant_id;

        return DB::transaction(function () use ($tenant, $number, $mode, $siteUser, $version) {
            $company = Tenant::query()->whereKey($tenant)->lockForUpdate()->first();
            $batch = self::lockedNumber($tenant, $number);
            $who = self::clip($siteUser, 120);

            if ($mode === 'apply') {
                if ($batch->status === 'applying') {
                    return $batch;
                }
                if ($batch->status === 'replaced') {
                    throw new SyncRefused('replaced', 409, 'A newer change batch replaced this one. Check for changes again.');
                }
                if ($batch->status !== 'ready') {
                    throw new SyncRefused('not_ready', 409, 'This change batch is not waiting to be applied.');
                }
                $batch->forceFill(['status' => 'applying', 'site_user' => $who, 'started_at' => now(), 'plugin_version' => self::clip($version, 20)])->save();
                ActivityEntry::record('sync.batch_applying', $company, $batch, after: self::counts($batch) + ['on_site_by' => $who], kind: 'connector');

                return $batch;
            }

            if ($batch->status === 'undoing') {
                return $batch;
            }
            if (self::undoable($tenant)?->id !== $batch->id) {
                throw new SyncRefused('not_undoable', 409, 'Only the latest applied change batch, or the one being applied, can be undone. Undo the later ones first.');
            }
            // What waits was made against what the site shows now; it is made again when the undo ends.
            SiteBatch::query()->where('tenant_id', $tenant)->where('status', 'ready')->lockForUpdate()->get()
                ->each(fn (SiteBatch $ready) => self::replace($ready));
            $batch->forceFill(['status' => 'undoing', 'undo_user' => $who, 'undo_started_at' => now(), 'plugin_version' => self::clip($version, 20) ?? $batch->plugin_version])->save();
            ActivityEntry::record('sync.batch_undoing', $company, $batch, after: self::counts($batch) + ['on_site_by' => $who], kind: 'connector');

            return $batch;
        });
    }

    /**
     * One page of a batch for the site, after $after (a site id). For apply and
     * undo, what is sent is stored, so the finish knows what the site shows.
     * Facts no longer public are left out; a product left with none is cleared.
     *
     * @return array{items: list<array>, next: ?int}
     */
    public static function page(SiteConnector $connector, int $number, string $for, int $after, int $limit): array
    {
        $tenant = (int) $connector->tenant_id;
        $batch = SiteBatch::query()->where('tenant_id', $tenant)->where('number', $number)->first();
        if (! $batch) {
            throw new SyncRefused('unknown_batch', 404);
        }
        $wanted = ['apply' => ['applying'], 'undo' => ['undoing'], 'preview' => ['ready', 'applying', 'applied', 'undoing']][$for];
        if (! in_array($batch->status, $wanted, true)) {
            throw new SyncRefused($batch->status === 'replaced' ? 'replaced' : 'wrong_state', 409,
                $batch->status === 'replaced' ? 'A newer change batch replaced this one. Check for changes again.' : 'This change batch is '.mb_strtolower($batch->label()).'.');
        }
        $limit = max(1, min(self::PAGE, $limit));
        $items = SiteBatchItem::query()->where('tenant_id', $tenant)->where('site_batch_id', $batch->id)->where('site_id', '>', $after)
            ->orderBy('site_id')->limit($limit + 1)->get();
        $next = $items->count() > $limit ? (int) $items[$limit - 1]->site_id : null;
        $items = $items->take($limit);
        $public = self::publicNow($tenant, $items->pluck('site_id')->all());

        $out = [];
        foreach ($items as $item) {
            $now = $public[$item->site_id] ?? [];
            $facts = match ($for) {
                'undo' => self::stillPublic($item->before, $now),
                default => $item->action === 'set' ? self::stillPublic($item->facts, $now) : [],
            };
            if ($for === 'apply') {
                $item->forceFill(['sent' => $facts, 'sent_at' => now()])->save();
            } elseif ($for === 'undo') {
                $item->forceFill(['restore' => $facts, 'restore_at' => now()])->save();
            }
            $row = ['site_id' => $item->site_id, 'action' => $facts === [] ? 'clear' : 'set', 'facts' => $facts];
            if ($for === 'preview') {
                $row['before'] = array_values((array) $item->before);
            }
            $out[] = $row;
        }

        return ['items' => $out, 'next' => $next];
    }

    /**
     * The site says it applied or undid every product of the batch. Brain
     * Bank's record of the site follows what it was sent; products the site
     * no longer has are dropped from it.
     *
     * @param  list<int>  $missing
     */
    public static function finish(SiteConnector $connector, int $number, string $mode, ?string $siteUser, array $missing): SiteBatch
    {
        $tenant = (int) $connector->tenant_id;

        $batch = DB::transaction(function () use ($tenant, $number, $mode, $siteUser, $missing) {
            $company = Tenant::query()->whereKey($tenant)->lockForUpdate()->first();
            $batch = self::lockedNumber($tenant, $number);
            $done = $mode === 'apply' ? 'applied' : 'undone';
            if ($batch->status === $done) {
                return $batch; // said twice
            }
            if ($batch->status !== ($mode === 'apply' ? 'applying' : 'undoing')) {
                throw new SyncRefused('wrong_state', 409, 'This change batch is '.mb_strtolower($batch->label()).'.');
            }
            $column = $mode === 'apply' ? 'sent_at' : 'restore_at';
            $left = SiteBatchItem::query()->where('tenant_id', $tenant)->where('site_batch_id', $batch->id)->whereNull($column)->count();
            if ($left > 0) {
                throw new SyncRefused('not_finished', 422, "{$left} products of this batch were not fetched yet. Resume.");
            }

            $gone = array_flip(array_map('intval', $missing));
            $field = $mode === 'apply' ? 'sent' : 'restore';
            $written = $before = $missingCount = 0;
            SiteBatchItem::query()->where('tenant_id', $tenant)->where('site_batch_id', $batch->id)->orderBy('id')
                ->chunkById(self::CHUNK, function ($items) use ($tenant, $batch, $gone, $field, &$written, &$before, &$missingCount) {
                    $deletes = [];
                    $upserts = [];
                    foreach ($items as $item) {
                        $facts = array_values((array) $item->{$field});
                        $before += count((array) $item->before);
                        if ($facts === []) {
                            $deletes[] = $item->site_id;
                        } elseif (isset($gone[$item->site_id])) {
                            // Not on the site: remembered with the hash of what was sent, so it is not sent again until that changes.
                            $missingCount++;
                            $upserts[] = ['tenant_id' => $tenant, 'site_id' => $item->site_id, 'facts' => '[]', 'hash' => self::hash($facts),
                                'facts_count' => 0, 'missing' => true, 'batch_number' => $batch->number, 'updated_at' => now()];
                        } else {
                            $written += count($facts);
                            $upserts[] = ['tenant_id' => $tenant, 'site_id' => $item->site_id,
                                'facts' => json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                'hash' => self::hash($facts), 'facts_count' => count($facts), 'missing' => false, 'batch_number' => $batch->number, 'updated_at' => now()];
                        }
                    }
                    if ($deletes !== []) {
                        SiteProduct::query()->where('tenant_id', $tenant)->whereIn('site_id', $deletes)->delete();
                    }
                    if ($upserts !== []) {
                        SiteProduct::query()->upsert($upserts, ['tenant_id', 'site_id'], ['facts', 'hash', 'facts_count', 'missing', 'batch_number', 'updated_at']);
                    }
                });
            // A full batch: the site cleared every product the batch does not name.
            if ($mode === 'apply' && $batch->full) {
                SiteProduct::query()->where('tenant_id', $tenant)
                    ->whereNotIn('site_id', SiteBatchItem::query()->select('site_id')->where('tenant_id', $tenant)->where('site_batch_id', $batch->id))
                    ->delete();
            }

            $who = self::clip($siteUser, 120);
            if ($mode === 'apply') {
                $batch->forceFill(['status' => 'applied', 'applied_at' => now(), 'written' => $written, 'missing' => $missingCount,
                    'site_user' => $who ?? $batch->site_user])->save();
                ActivityEntry::record('sync.batch_applied', $company, $batch, after: self::counts($batch) + array_filter([
                    'written' => $written, 'missing' => $missingCount ?: null, 'on_site_by' => $batch->site_user]), kind: 'connector');
            } else {
                $batch->forceFill(['status' => 'undone', 'undone_at' => now(), 'restored' => $written, 'left_out' => max(0, $before - $written),
                    'undo_user' => $who ?? $batch->undo_user])->save();
                ActivityEntry::record('sync.batch_undone', $company, $batch, after: ['number' => $batch->number, 'restored' => $written,
                    'left_out' => $batch->left_out, 'on_site_by' => $batch->undo_user], kind: 'connector');
            }
            PrepareSiteBatch::dispatch($tenant)->afterCommit();

            return $batch;
        });

        return $batch;
    }

    /** The state of a batch, for the site. */
    public static function state(?SiteBatch $batch, ?SiteBatch $undoable = null): ?array
    {
        if (! $batch) {
            return null;
        }

        return [
            'number' => $batch->number,
            'status' => $batch->status,
            'full' => $batch->full,
            'products_set' => $batch->products_set,
            'products_cleared' => $batch->products_cleared,
            'facts' => $batch->facts,
            'facts_removed' => $batch->facts_removed,
            'more' => $batch->more,
            'prepared_at' => $batch->created_at?->toIso8601String(),
            'applied_by' => $batch->site_user,
            'applied_at' => $batch->applied_at?->toIso8601String(),
            'undone_by' => $batch->undo_user,
            'undone_at' => $batch->undone_at?->toIso8601String(),
            'undoable' => $undoable !== null && $undoable->id === $batch->id,
        ];
    }

    // ------------------------------------------------------------------ the schedule

    /** Every five minutes: a batch for each company with a site connection whose site shows something other than the public copy. */
    public static function sweep(): void
    {
        $tenants = SiteConnector::query()->where('active', true)->pluck('tenant_id')->map(fn ($id) => (int) $id)->all();
        foreach ($tenants as $tenant) {
            PrepareSiteBatch::dispatch($tenant);
        }
    }

    /** After a change of the public copy: the company's next batch, from the queue. */
    public static function changed(int $tenant): void
    {
        if (SiteConnector::query()->where('tenant_id', $tenant)->exists()) {
            PrepareSiteBatch::dispatch($tenant)->afterCommit();
        }
    }

    // ------------------------------------------------------------------ helpers

    private static function lockedNumber(int $tenant, int $number): SiteBatch
    {
        $batch = SiteBatch::query()->where('tenant_id', $tenant)->where('number', $number)->lockForUpdate()->first();
        if (! $batch) {
            throw new SyncRefused('unknown_batch', 404);
        }

        return $batch;
    }

    private static function counts(SiteBatch $batch): array
    {
        return ['number' => $batch->number, 'set' => $batch->products_set, 'cleared' => $batch->products_cleared, 'facts' => $batch->facts];
    }

    private static function clip(?string $value, int $length): ?string
    {
        $value = $value !== null ? trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '') : null;

        return $value !== null && $value !== '' ? mb_substr($value, 0, $length) : null;
    }

    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['batch' => $message]);
    }
}
