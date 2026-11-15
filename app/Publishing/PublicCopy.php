<?php

namespace App\Publishing;

use App\Jobs\WithdrawPublicFacts;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\PublishWithdrawal;
use App\Models\Tenant;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The public copy in the public database (docs/PUBLISHING.md). The only code
 * that writes it: a signed publish batch and its roll back (Batches), and
 * withdrawals.
 *
 * A fact may be in the public copy only while it is approved or corrected,
 * public, not held internal by a reviewer, of a kind the signed policy lets
 * the company show, and with the value the company holds now. A fact that
 * stops meeting this is WITHDRAWN at once, without waiting for a batch: right
 * after the decision for a few facts, by a queued job for many, and by a
 * sweep every five minutes in case either was missed. Putting a fact in
 * always needs a signed batch.
 */
final class PublicCopy
{
    /** Why a fact left the public copy without a batch. */
    public const REASONS = [
        'internal' => 'Made internal',
        'not_approved' => 'No longer approved',
        'held' => 'A reviewer asked to keep it internal',
        'kind' => 'Its kind is internal in the signed policy',
        'value' => 'Its value changed: the new one goes public with the next batch',
        'gone' => 'The fact is gone',
    ];

    /** Facts checked straight after a decision; more go to the queued job. */
    public const SYNC_MAX = 200;

    public const CHUNK = 500;

    /** Seconds a request waits for a publish in progress before leaving the withdrawal to the job. */
    public const LOCK_WAIT = 5;

    public static function db(): Connection
    {
        return DB::connection('public');
    }

    /** One lock per company for every write to its public copy. */
    public static function lock(int $tenant): Lock
    {
        return Cache::lock('publishing:'.$tenant, 600);
    }

    /**
     * What the public copy holds for a fact: its kind, the attribute as the
     * source wrote it, and the company's value (its correction when it made one).
     *
     * @return array{site_id: int, kind: string, attribute: string, value: string, unit: ?string}
     */
    public static function row(Fact $fact): array
    {
        $corrected = $fact->own_value !== null;
        $unit = $corrected ? $fact->own_unit : $fact->unit;

        return [
            'site_id' => (int) $fact->site_id,
            'kind' => (string) $fact->kind,
            'attribute' => (string) $fact->attribute,
            'value' => (string) ($corrected ? $fact->own_value : $fact->value),
            'unit' => $unit !== null && $unit !== '' ? (string) $unit : null,
        ];
    }

    /** Facts that may be shown under the policy kinds, in products the company's families hold now. */
    public static function eligible(int $tenant, array $kinds): Builder
    {
        return self::exposable(Fact::query()->where('tenant_id', $tenant), $kinds)
            ->whereIn('site_id', CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)
                ->whereIn('catalog_export_id', CatalogFamily::query()->select('current_export_id')->where('tenant_id', $tenant)->whereNotNull('current_export_id')));
    }

    /** The four conditions on the fact itself (approved, public, not held, kind allowed). */
    public static function exposable(Builder $query, array $kinds): Builder
    {
        return $query->whereIn('status', Fact::SETTLED)->where('visibility', 'public')->whereNull('held_internal_at')
            ->whereIn('kind', $kinds === [] ? ['-'] : $kinds);
    }

    /** Why this public row must leave the public copy now, or null when it may stay. */
    public static function reason(?Fact $fact, array $kinds, array $public): ?string
    {
        return match (true) {
            $fact === null => 'gone',
            ! in_array($fact->status, Fact::SETTLED, true) => 'not_approved',
            $fact->held_internal_at !== null => 'held',
            $fact->visibility !== 'public' => 'internal',
            ! in_array($fact->kind, $kinds, true) => 'kind',
            self::differs(self::row($fact), $public) => 'value',
            default => null,
        };
    }

    /** The parts that say something: a new attribute name alone waits for the next batch. */
    public static function differs(array $row, array $public): bool
    {
        return $row['value'] !== (string) $public['value'] || $row['unit'] !== ($public['unit'] ?? null)
            || $row['kind'] !== (string) $public['kind'] || $row['site_id'] !== (int) $public['site_id'];
    }

    /**
     * The company's public rows, by fact id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function rows(int $tenant, ?array $factIds = null): array
    {
        $rows = [];
        $query = self::db()->table('public_facts')->where('tenant_id', $tenant)
            ->select(['id', 'fact_id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'batch_number', 'published_at']);
        if ($factIds !== null) {
            foreach (array_chunk(array_values(array_unique(array_map('intval', $factIds))), self::CHUNK) as $chunk) {
                foreach ((clone $query)->whereIn('fact_id', $chunk)->get() as $row) {
                    $rows[(int) $row->fact_id] = self::plain($row);
                }
            }

            return $rows;
        }
        foreach ($query->orderBy('id')->lazyById(self::CHUNK) as $row) {
            $rows[(int) $row->fact_id] = self::plain($row);
        }

        return $rows;
    }

    /** The public row as stored, for a batch item's "before". */
    private static function plain(object $row): array
    {
        return ['site_id' => (int) $row->site_id, 'kind' => (string) $row->kind, 'attribute' => (string) $row->attribute,
            'value' => (string) $row->value, 'unit' => $row->unit !== null ? (string) $row->unit : null,
            'batch_number' => (int) $row->batch_number, 'published_at' => $row->published_at !== null ? (string) $row->published_at : null];
    }

    /**
     * After the current transaction: take out of the public copy what may no
     * longer be shown. A few named facts are checked at once; otherwise, or
     * when that fails, the queued job checks the whole company.
     */
    public static function recheck(int $tenant, array $factIds = []): void
    {
        DB::afterCommit(function () use ($tenant, $factIds) {
            if ($factIds !== [] && count($factIds) <= self::SYNC_MAX) {
                try {
                    if (self::withdraw($tenant, $factIds, wait: self::LOCK_WAIT) !== null) {
                        return;
                    }
                } catch (Throwable $e) {
                    report($e);
                }
            }
            WithdrawPublicFacts::dispatch($tenant);
        });
    }

    /**
     * Withdraw the public rows of the company (or of these facts) that may no
     * longer be shown. Returns how many left, or null when the lock was busy
     * for longer than $wait seconds.
     */
    public static function withdraw(int $tenant, ?array $factIds = null, int $wait = 30): ?int
    {
        $lock = self::lock($tenant);
        if (! $lock->block($wait)) {
            return null;
        }
        try {
            return self::withdrawLocked($tenant, $factIds);
        } finally {
            $lock->release();
        }
    }

    /** As withdraw(), for a caller that holds the company's lock. */
    public static function withdrawLocked(int $tenant, ?array $factIds = null): int
    {
        $public = self::rows($tenant, $factIds);
        if ($public === []) {
            return 0;
        }
        $kinds = Policy::publicKinds($tenant);
        $out = [];
        foreach (array_chunk(array_keys($public), self::CHUNK) as $chunk) {
            $facts = Fact::query()->where('tenant_id', $tenant)->whereIn('id', $chunk)
                ->get(['id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'own_value', 'own_unit', 'status', 'visibility', 'held_internal_at'])->keyBy('id');
            foreach ($chunk as $id) {
                $reason = self::reason($facts[$id] ?? null, $kinds, $public[$id]);
                if ($reason !== null) {
                    $out[$id] = $reason;
                }
            }
        }
        if ($out === []) {
            return 0;
        }

        self::apply($tenant, [], array_keys($out));
        $now = now();
        foreach (array_chunk(array_keys($out), self::CHUNK) as $chunk) {
            PublishWithdrawal::query()->insert(array_map(fn ($id) => ['tenant_id' => $tenant, 'fact_id' => $id,
                'site_id' => $public[$id]['site_id'], 'reason' => $out[$id], 'row' => json_encode($public[$id]), 'created_at' => $now], $chunk));
        }
        ActivityEntry::record('publish.facts_withdrawn', Tenant::query()->find($tenant),
            after: ['facts' => count($out), 'reasons' => implode(', ', array_map(fn ($reason, $n) => mb_strtolower(explode(':', self::REASONS[$reason])[0]).' ('.$n.')',
                array_keys($counts = array_count_values($out)), $counts))], kind: 'system');

        return count($out);
    }

    /**
     * Write the public copy in one transaction of the public database: delete
     * $deletes (fact ids), write $rows (fact id => row with batch_number and
     * published_at), then the products and the company's line. The caller
     * holds the company's lock.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<int>  $deletes
     * @param  ?array{batch_number: int, policy_version: int, published_at: mixed}  $meta  null keeps the company's line as it is (withdrawals)
     */
    public static function apply(int $tenant, array $rows, array $deletes, ?array $meta = null): void
    {
        $sites = [];
        self::db()->transaction(function () use ($tenant, $rows, $deletes, $meta, &$sites) {
            $table = self::db()->table('public_facts');
            foreach (array_chunk($deletes, self::CHUNK) as $chunk) {
                $sites = array_merge($sites, (clone $table)->where('tenant_id', $tenant)->whereIn('fact_id', $chunk)->pluck('site_id')->all());
                (clone $table)->where('tenant_id', $tenant)->whereIn('fact_id', $chunk)->delete();
            }
            foreach (array_chunk($rows, self::CHUNK, true) as $chunk) {
                $old = (clone $table)->where('tenant_id', $tenant)->whereIn('fact_id', array_keys($chunk))->pluck('site_id')->all();
                $sites = array_merge($sites, $old, array_column($chunk, 'site_id'));
                $values = [];
                foreach ($chunk as $factId => $row) {
                    $values[] = ['tenant_id' => $tenant, 'fact_id' => $factId, 'site_id' => $row['site_id'], 'kind' => $row['kind'],
                        'attribute' => mb_substr($row['attribute'], 0, 120), 'value' => mb_substr($row['value'], 0, 500),
                        'unit' => $row['unit'] !== null ? mb_substr($row['unit'], 0, 40) : null,
                        'batch_number' => $row['batch_number'], 'published_at' => $row['published_at']];
                }
                (clone $table)->upsert($values, ['tenant_id', 'fact_id'], ['site_id', 'kind', 'attribute', 'value', 'unit', 'batch_number', 'published_at']);
            }
            self::entities($tenant, array_values(array_unique(array_map('intval', $sites))));
            self::meta($tenant, $meta);
        });
        // The company's site shows the public copy: its next change batch (docs/SITE-SYNC.md).
        if ($rows !== [] || $deletes !== []) {
            SiteSync::changed($tenant);
        }
    }

    /** The products of these site ids: written while they have a public fact, removed when they have none. */
    private static function entities(int $tenant, array $siteIds): void
    {
        $now = now();
        foreach (array_chunk($siteIds, self::CHUNK) as $chunk) {
            $counts = self::db()->table('public_facts')->where('tenant_id', $tenant)->whereIn('site_id', $chunk)
                ->selectRaw('site_id, count(*) as n')->groupBy('site_id')->pluck('n', 'site_id')->map(fn ($n) => (int) $n);
            $gone = array_values(array_diff($chunk, $counts->keys()->map(fn ($id) => (int) $id)->all()));
            if ($gone !== []) {
                self::db()->table('public_entities')->where('tenant_id', $tenant)->whereIn('site_id', $gone)->delete();
            }
            if ($counts->isEmpty()) {
                continue;
            }
            $latest = CatalogItem::query()->selectRaw('max(id)')->where('tenant_id', $tenant)->whereIn('site_id', $counts->keys())->groupBy('site_id');
            $items = CatalogItem::query()->where('tenant_id', $tenant)->whereIn('id', $latest)->get(['site_id', 'title', 'sku', 'url'])->keyBy('site_id');
            $families = self::families($tenant, $counts->keys()->all());
            $values = [];
            foreach ($counts as $siteId => $n) {
                $item = $items[$siteId] ?? null;
                $values[] = ['tenant_id' => $tenant, 'site_id' => (int) $siteId, 'title' => mb_substr((string) ($item?->title ?? 'Product '.$siteId), 0, 255),
                    'sku' => $item?->sku, 'url' => $item?->url, 'families' => json_encode($families[$siteId] ?? []), 'facts' => $n, 'updated_at' => $now];
            }
            self::db()->table('public_entities')->upsert($values, ['tenant_id', 'site_id'], ['title', 'sku', 'url', 'families', 'facts', 'updated_at']);
        }
    }

    /** @return array<int, list<string>> site id => names of the families that hold the product now */
    private static function families(int $tenant, array $siteIds): array
    {
        $families = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('current_export_id')->get(['name', 'current_export_id'])
            ->groupBy('current_export_id');
        $names = [];
        CatalogItem::query()->where('tenant_id', $tenant)->whereIn('site_id', $siteIds)->whereIn('catalog_export_id', $families->keys())
            ->get(['site_id', 'catalog_export_id'])
            ->each(function (CatalogItem $item) use ($families, &$names) {
                foreach ($families[$item->catalog_export_id] ?? [] as $family) {
                    $names[(int) $item->site_id][] = (string) $family->name;
                }
            });

        return array_map(fn (array $list) => array_values(array_unique($list)), $names);
    }

    private static function meta(int $tenant, ?array $meta): void
    {
        $facts = self::db()->table('public_facts')->where('tenant_id', $tenant)->count();
        $entities = self::db()->table('public_entities')->where('tenant_id', $tenant)->count();
        $table = self::db()->table('public_meta');
        if ($meta === null) {
            $table->where('tenant_id', $tenant)->update(['facts' => $facts, 'entities' => $entities, 'updated_at' => now()]);

            return;
        }
        $table->upsert([['tenant_id' => $tenant, 'batch_number' => $meta['batch_number'], 'policy_version' => $meta['policy_version'],
            'facts' => $facts, 'entities' => $entities, 'published_at' => $meta['published_at'], 'updated_at' => now()]],
            ['tenant_id'], ['batch_number', 'policy_version', 'facts', 'entities', 'published_at', 'updated_at']);
    }

    /** The company's line in the public copy: which batch it comes from, how many facts and products. */
    public static function stats(int $tenant): ?object
    {
        return self::db()->table('public_meta')->where('tenant_id', $tenant)->first();
    }

    /** Companies that have a public copy (the sweep). @return list<int> */
    public static function tenants(): array
    {
        return self::db()->table('public_meta')->where('facts', '>', 0)->pluck('tenant_id')->map(fn ($id) => (int) $id)->all();
    }
}
