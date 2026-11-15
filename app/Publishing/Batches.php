<?php

namespace App\Publishing;

use App\Jobs\PublishBatch as PublishBatchJob;
use App\Jobs\WithdrawPublicFacts;
use App\Models\ActivityEntry;
use App\Models\Fact;
use App\Models\Membership;
use App\Models\PublishBatch;
use App\Models\PublishItem;
use App\Models\PublishPolicy;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Publish batches (docs/PUBLISHING.md; system plan A12 and the CEO's
 * sign-off). A batch is the list of differences between what may be public
 * now and what the public copy holds:
 *
 * 1. Prepared (K4): added, changed and removed facts, at most MAX_ITEMS (the
 *    rest waits for the next batch). One open batch per company.
 * 2. Signed (K5, a member of the company, never the person who prepared it),
 *    with the signer's password. Signing refuses a list the knowledge or the
 *    policy has changed since: the batch is out of date and is prepared again.
 * 3. Published by a background job, in one transaction of the public database.
 *    Each added or changed fact is checked once more: one that may no longer
 *    be shown, or whose value moved, is left out.
 * 4. Rolled back (K4 or K5), while it is the latest published batch: what it
 *    added or changed is taken out, and what it removed is put back when it is
 *    still allowed and still the company's value.
 */
final class Batches
{
    public const MAX_ITEMS = 5000;

    public const CHUNK = 500;

    /** A batch the job has not finished after this many minutes stopped; the sweep says so. */
    public const STUCK_MINUTES = 15;

    public const REASON_MAX = 500;

    // ------------------------------------------------------------------ who

    /** The publish screens: the Super Admin, CEOs, and people who make facts public, prepare or sign batches. */
    public static function canSee(User $user, ?Tenant $company): bool
    {
        return $company !== null && ($user->managesPeopleIn($company) || $user->holds('K3', $company)
            || $user->holds('K4', $company) || $user->holds('K5', $company));
    }

    public static function canPrepare(User $user, Tenant $company): bool
    {
        return $user->holds('K4', $company);
    }

    /** Signing is the company's own act: an active member with K5, never the Super Admin. */
    public static function canSign(User $user, Tenant $company): bool
    {
        return ! $user->is_super_admin && (bool) $user->membershipIn($company)?->allows('K5');
    }

    public static function canRollBack(User $user, Tenant $company): bool
    {
        return self::canPrepare($user, $company) || self::canSign($user, $company);
    }

    /** @return list<int> the company's members who sign (for the bell) */
    public static function signers(Tenant $company): array
    {
        return Membership::query()->where('tenant_id', $company->id)->where('status', 'active')->get(['user_id', 'level', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('K5'))->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    // ------------------------------------------------------------------ reading

    public static function open(Tenant $company): ?PublishBatch
    {
        return PublishBatch::query()->where('tenant_id', $company->id)->whereIn('status', PublishBatch::OPEN)->orderByDesc('id')->first();
    }

    /** The published batch a roll back would take back: the latest one still published. */
    public static function latestPublished(int $tenant): ?PublishBatch
    {
        return PublishBatch::query()->where('tenant_id', $tenant)->whereIn('status', ['published', 'rolling_back'])->orderByDesc('number')->first();
    }

    /**
     * What a batch would hold now: removals first (fewer things shown), then
     * changes, then additions, each by fact id; at most MAX_ITEMS.
     *
     * @return array{items: list<array{fact_id: int, site_id: int, action: string, before: ?array, after: ?array}>, more: int, digest: string}
     */
    public static function diff(int $tenant, PublishPolicy $policy): array
    {
        $now = [];
        PublicCopy::eligible($tenant, $policy->publicKinds())
            ->select(['id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'own_value', 'own_unit'])
            ->chunkById(self::CHUNK, function ($facts) use (&$now) {
                foreach ($facts as $fact) {
                    $now[(int) $fact->id] = PublicCopy::row($fact);
                }
            });
        $public = PublicCopy::rows($tenant);

        $remove = $change = $add = [];
        foreach ($public as $id => $row) {
            if (! isset($now[$id])) {
                $remove[] = ['fact_id' => $id, 'site_id' => $row['site_id'], 'action' => 'remove', 'before' => $row, 'after' => null];
            } elseif (self::shown($row) !== $now[$id]) {
                $change[] = ['fact_id' => $id, 'site_id' => $now[$id]['site_id'], 'action' => 'change', 'before' => $row, 'after' => $now[$id]];
            }
        }
        foreach ($now as $id => $row) {
            if (! isset($public[$id])) {
                $add[] = ['fact_id' => $id, 'site_id' => $row['site_id'], 'action' => 'add', 'before' => null, 'after' => $row];
            }
        }
        foreach ([&$remove, &$change, &$add] as &$list) {
            usort($list, fn ($a, $b) => $a['fact_id'] <=> $b['fact_id']);
        }
        unset($list);
        $all = array_merge($remove, $change, $add);
        $items = array_slice($all, 0, self::MAX_ITEMS);

        return ['items' => $items, 'more' => count($all) - count($items), 'digest' => self::digest($items)];
    }

    /** A public row without its batch fields, comparable with PublicCopy::row(). */
    private static function shown(array $row): array
    {
        return ['site_id' => $row['site_id'], 'kind' => $row['kind'], 'attribute' => $row['attribute'], 'value' => $row['value'], 'unit' => $row['unit']];
    }

    private static function digest(array $items): string
    {
        return hash('sha256', json_encode(array_map(fn ($i) => [$i['action'], $i['fact_id'], $i['after']], $items)));
    }

    // ------------------------------------------------------------------ prepare, sign, discard, retry

    public static function prepare(Tenant $company, User $actor): PublishBatch
    {
        return DB::transaction(function () use ($company, $actor) {
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            $policy = Policy::current($company);
            if (! $policy) {
                self::fail('The policy table is not signed yet. Nothing can be published before it is.');
            }
            if ($open = self::open($company)) {
                self::fail("Batch {$open->number} is still open. Finish or discard it first.");
            }
            $diff = self::diff($company->id, $policy);
            if ($diff['items'] === []) {
                self::fail('Nothing to publish: the public copy already holds every approved public fact.');
            }
            $counts = array_count_values(array_column($diff['items'], 'action'));
            $batch = PublishBatch::query()->forceCreate([
                'tenant_id' => $company->id,
                'number' => (int) PublishBatch::query()->where('tenant_id', $company->id)->max('number') + 1,
                'status' => 'prepared', 'publish_policy_id' => $policy->id,
                'added' => $counts['add'] ?? 0, 'changed' => $counts['change'] ?? 0, 'removed' => $counts['remove'] ?? 0,
                'more' => $diff['more'], 'digest' => $diff['digest'], 'prepared_by' => $actor->id,
            ]);
            foreach (array_chunk($diff['items'], self::CHUNK) as $chunk) {
                PublishItem::query()->insert(array_map(fn ($i) => ['tenant_id' => $company->id, 'publish_batch_id' => $batch->id,
                    'fact_id' => $i['fact_id'], 'site_id' => $i['site_id'], 'action' => $i['action'],
                    'before' => $i['before'] !== null ? json_encode($i['before']) : null,
                    'after' => $i['after'] !== null ? json_encode($i['after']) : null], $chunk));
            }
            ActivityEntry::record('publish.batch_prepared', $company, $batch, after: self::counts($batch) + ['more' => $batch->more]);

            return $batch;
        });
    }

    /** Sign the batch (the caller checked the password). */
    public static function sign(Tenant $company, User $actor, int $batchId): PublishBatch
    {
        if (! self::canSign($actor, $company)) {
            self::fail('Only a person of the company who signs publish batches can sign it.', 'password');
        }

        $stale = null;
        $batch = DB::transaction(function () use ($company, $actor, $batchId, &$stale) {
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            $batch = self::locked($company, $batchId);
            if ($batch->status !== 'prepared') {
                self::fail('This batch is not waiting for a signature any more.', 'password');
            }
            if ((int) $batch->prepared_by === $actor->id) {
                self::fail('You prepared this batch, so another person signs it.', 'password');
            }
            $policy = Policy::current($company);
            if (! $policy || $policy->id !== (int) $batch->publish_policy_id || self::diff($company->id, $policy)['digest'] !== $batch->digest) {
                $stale = self::stale($batch, $policy?->id === (int) $batch->publish_policy_id ? 'knowledge' : 'policy');

                return $batch;
            }
            $batch->forceFill(['status' => 'signed', 'signed_by' => $actor->id, 'signed_at' => now()])->save();
            ActivityEntry::record('publish.batch_signed', $company, $batch, after: self::counts($batch));
            PublishBatchJob::dispatch($batch->id)->afterCommit();

            return $batch;
        });
        if ($stale) {
            self::fail('The knowledge or the policy changed since this batch was prepared, so it is out of date. Prepare a new batch.', 'password');
        }

        return $batch;
    }

    public static function discard(Tenant $company, User $actor, int $batchId): void
    {
        DB::transaction(function () use ($company, $actor, $batchId) {
            $batch = self::locked($company, $batchId);
            if (! in_array($batch->status, ['prepared', 'failed'], true)) {
                self::fail('Only a batch waiting for a signature, or one that failed, can be discarded.');
            }
            $before = $batch->status;
            $batch->forceFill(['status' => 'discarded', 'ended_by' => $actor->id])->save();
            ActivityEntry::record('publish.batch_discarded', $company, $batch, before: ['status' => $before], after: ['status' => 'discarded']);
        });
    }

    /** A failed batch is published again (nothing of it was written: the public copy is written in one transaction). */
    public static function retry(Tenant $company, User $actor, int $batchId): void
    {
        DB::transaction(function () use ($company, $batchId) {
            $batch = self::locked($company, $batchId);
            if ($batch->status !== 'failed') {
                self::fail('Only a batch that failed can be tried again.');
            }
            $batch->forceFill(['status' => 'signed', 'error' => null])->save();
            ActivityEntry::record('publish.batch_retried', $company, $batch);
            PublishBatchJob::dispatch($batch->id)->afterCommit();
        });
    }

    /** Prepared batches of the company no longer match: the knowledge or the policy changed. */
    public static function staleOpen(Tenant $company, string $why): void
    {
        PublishBatch::query()->where('tenant_id', $company->id)->where('status', 'prepared')->lockForUpdate()->get()
            ->each(fn (PublishBatch $batch) => self::stale($batch, $why));
    }

    private static function stale(PublishBatch $batch, string $why): PublishBatch
    {
        $batch->forceFill(['status' => 'stale'])->save();
        $because = ['knowledge' => 'the knowledge changed', 'policy' => 'a new policy was signed', 'rollback' => 'a batch was rolled back'][$why] ?? $why;
        ActivityEntry::record('publish.batch_stale', Tenant::query()->find($batch->tenant_id), $batch, after: ['because' => $because], kind: 'system');

        return $batch;
    }

    // ------------------------------------------------------------------ roll back

    public static function rollBack(Tenant $company, User $actor, int $batchId, ?string $reason): void
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            self::fail('Say why this batch is rolled back.', 'reason');
        }
        DB::transaction(function () use ($company, $actor, $batchId, $reason) {
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            $batch = self::locked($company, $batchId);
            if ($batch->status !== 'published') {
                self::fail('Only a published batch can be rolled back.', 'reason');
            }
            if (self::latestPublished($company->id)?->id !== $batch->id) {
                self::fail('Only the latest published batch can be rolled back. Roll back the later ones first.', 'reason');
            }
            if ($open = PublishBatch::query()->where('tenant_id', $company->id)->whereIn('status', PublishBatch::WORKING)->where('id', '!=', $batch->id)->first()) {
                self::fail("Batch {$open->number} is being published. Wait until it is done.", 'reason');
            }
            self::staleOpen($company, 'rollback');
            $batch->forceFill(['status' => 'rolling_back', 'rolled_back_by' => $actor->id, 'reason' => mb_substr($reason, 0, self::REASON_MAX), 'error' => null])->save();
            ActivityEntry::record('publish.batch_rolling_back', $company, $batch, after: self::counts($batch));
            PublishBatchJob::dispatch($batch->id)->afterCommit();
        });
    }

    // ------------------------------------------------------------------ the background work

    /** The job: publish a signed batch, or roll back one. Returns false when the company's lock was busy (try later). */
    public static function work(int $batchId): bool
    {
        $batch = PublishBatch::query()->find($batchId);
        if (! $batch || ! in_array($batch->status, PublishBatch::WORKING, true)) {
            return true;
        }
        $lock = PublicCopy::lock((int) $batch->tenant_id);
        if (! $lock->get()) {
            return false;
        }
        try {
            $batch->refresh();
            match ($batch->status) {
                'signed', 'publishing' => self::publish($batch),
                'rolling_back' => self::undo($batch),
                default => null,
            };
        } finally {
            $lock->release();
        }

        return true;
    }

    private static function publish(PublishBatch $batch): void
    {
        $company = Tenant::query()->find($batch->tenant_id);
        $batch->forceFill(['status' => 'publishing', 'attempts' => $batch->attempts + 1])->save();
        try {
            $items = PublishItem::query()->where('tenant_id', $batch->tenant_id)->where('publish_batch_id', $batch->id)->orderBy('id')->get();
            $kinds = $batch->policy?->publicKinds() ?? [];
            $facts = self::facts($batch->tenant_id, $items->whereIn('action', ['add', 'change'])->pluck('fact_id')->all(), $kinds);
            $now = now();
            $rows = $deletes = $outcome = [];
            foreach ($items as $item) {
                if ($item->action === 'remove') {
                    $deletes[] = (int) $item->fact_id;
                    $outcome[$item->id] = 'published';
                } elseif (isset($facts[$item->fact_id]) && PublicCopy::row($facts[$item->fact_id]) === $item->after) {
                    $rows[(int) $item->fact_id] = $item->after + ['batch_number' => $batch->number, 'published_at' => $now];
                    $outcome[$item->id] = 'published';
                } else {
                    $outcome[$item->id] = 'skipped';
                }
            }
            PublicCopy::apply($batch->tenant_id, $rows, $deletes,
                ['batch_number' => $batch->number, 'policy_version' => (int) $batch->policy?->version, 'published_at' => $now]);
            self::outcomes($batch, $outcome);
            $skipped = count(array_filter($outcome, fn ($o) => $o === 'skipped'));
            $batch->forceFill(['status' => 'published', 'published_at' => $now, 'skipped' => $skipped, 'error' => null])->save();
            ActivityEntry::record('publish.batch_published', $company, $batch, after: self::counts($batch) + ['skipped' => $skipped], kind: 'system');
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['status' => 'failed', 'error' => mb_substr(self::clean($e), 0, 255)])->save();
            ActivityEntry::record('publish.batch_failed', $company, $batch, kind: 'system');
        }
    }

    private static function undo(PublishBatch $batch): void
    {
        $company = Tenant::query()->find($batch->tenant_id);
        try {
            $items = PublishItem::query()->where('tenant_id', $batch->tenant_id)->where('publish_batch_id', $batch->id)
                ->where('outcome', 'published')->orderBy('id')->get();
            $kinds = Policy::publicKinds($batch->tenant_id);
            $facts = self::facts($batch->tenant_id, $items->whereIn('action', ['change', 'remove'])->pluck('fact_id')->all(), $kinds);
            $rows = $deletes = $outcome = [];
            foreach ($items as $item) {
                $fact = $facts[$item->fact_id] ?? null;
                // The row before this batch comes back only while the fact may be shown and still has that value.
                $back = $item->before !== null && $fact !== null && ! PublicCopy::differs(PublicCopy::row($fact), $item->before);
                if ($item->action === 'add') {
                    $deletes[] = (int) $item->fact_id;
                    $outcome[$item->id] = 'undone';
                } elseif ($back) {
                    $rows[(int) $item->fact_id] = $item->before;
                    $outcome[$item->id] = 'restored';
                } else {
                    if ($item->action === 'change') {
                        $deletes[] = (int) $item->fact_id;
                    }
                    $outcome[$item->id] = 'left_out';
                }
            }
            $previous = PublishBatch::query()->where('tenant_id', $batch->tenant_id)->where('status', 'published')
                ->where('number', '<', $batch->number)->orderByDesc('number')->first();
            PublicCopy::apply($batch->tenant_id, $rows, $deletes, ['batch_number' => (int) $previous?->number,
                'policy_version' => (int) Policy::current($batch->tenant_id)?->version, 'published_at' => $previous?->published_at]);
            self::outcomes($batch, $outcome);
            $restored = count(array_filter($outcome, fn ($o) => $o === 'restored'));
            $left = count(array_filter($outcome, fn ($o) => $o === 'left_out'));
            $batch->forceFill(['status' => 'rolled_back', 'rolled_back_at' => now(), 'restored' => $restored, 'left_out' => $left])->save();
            ActivityEntry::record('publish.batch_rolled_back', $company, $batch, after: ['undone' => count($outcome) - $restored - $left,
                'restored' => $restored, 'left_out' => $left], kind: 'system');
        } catch (Throwable $e) {
            report($e);
            $batch->forceFill(['status' => 'published', 'error' => mb_substr('The roll back failed: '.self::clean($e), 0, 255)])->save();
            ActivityEntry::record('publish.rollback_failed', $company, $batch, kind: 'system');
        }
    }

    /**
     * The facts among $ids that may be shown now (approved, public, not held, kind allowed).
     *
     * @return array<int, Fact>
     */
    private static function facts(int $tenant, array $ids, array $kinds): array
    {
        $facts = [];
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            PublicCopy::exposable(Fact::query()->where('tenant_id', $tenant)->whereIn('id', $chunk), $kinds)
                ->get(['id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'own_value', 'own_unit'])
                ->each(function (Fact $fact) use (&$facts) {
                    $facts[$fact->id] = $fact;
                });
        }

        return $facts;
    }

    private static function outcomes(PublishBatch $batch, array $outcome): void
    {
        foreach (array_keys(PublishItem::OUTCOMES) as $value) {
            $ids = array_keys(array_filter($outcome, fn ($o) => $o === $value));
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                PublishItem::query()->where('tenant_id', $batch->tenant_id)->whereIn('id', $chunk)->update(['outcome' => $value]);
            }
        }
    }

    /**
     * Every five minutes: withdraw what may no longer be shown (in case a
     * decision's own check was missed), report batches the job stopped
     * working on, and send again signed batches whose job was lost.
     */
    public static function sweep(): void
    {
        foreach (PublicCopy::tenants() as $tenant) {
            WithdrawPublicFacts::dispatch($tenant);
        }
        $old = now()->subMinutes(self::STUCK_MINUTES);
        PublishBatch::query()->whereIn('status', PublishBatch::WORKING)->where('updated_at', '<', $old)->orderBy('id')->limit(100)->get()
            ->each(function (PublishBatch $batch) {
                $lock = PublicCopy::lock((int) $batch->tenant_id);
                if (! $lock->get()) {
                    return; // still working
                }
                try {
                    $batch->refresh();
                    if ($batch->status === 'signed') {
                        $batch->touch();
                        PublishBatchJob::dispatch($batch->id);
                    } elseif ($batch->status === 'publishing') {
                        // The public copy is written in one transaction: if it names this batch, the job stopped after it.
                        if ((int) PublicCopy::stats((int) $batch->tenant_id)?->batch_number === $batch->number) {
                            self::finishLate($batch);
                        } else {
                            $batch->forceFill(['status' => 'failed', 'error' => 'Publishing stopped before the end and nothing was written. Try again.'])->save();
                            ActivityEntry::record('publish.batch_failed', Tenant::query()->find($batch->tenant_id), $batch, kind: 'system');
                        }
                    } elseif ($batch->status === 'rolling_back') {
                        $batch->touch();
                        PublishBatchJob::dispatch($batch->id);
                    }
                } finally {
                    $lock->release();
                }
            });
    }

    /** The job wrote the public copy and stopped before it said so: the outcomes are worked out again. */
    private static function finishLate(PublishBatch $batch): void
    {
        $public = PublicCopy::rows((int) $batch->tenant_id, PublishItem::query()->where('tenant_id', $batch->tenant_id)
            ->where('publish_batch_id', $batch->id)->pluck('fact_id')->all());
        $outcome = [];
        PublishItem::query()->where('tenant_id', $batch->tenant_id)->where('publish_batch_id', $batch->id)->orderBy('id')->get()
            ->each(function (PublishItem $item) use ($public, $batch, &$outcome) {
                $row = $public[$item->fact_id] ?? null;
                $outcome[$item->id] = $item->action === 'remove' || ($row !== null && $row['batch_number'] === $batch->number) ? 'published' : 'skipped';
            });
        self::outcomes($batch, $outcome);
        $skipped = count(array_filter($outcome, fn ($o) => $o === 'skipped'));
        $batch->forceFill(['status' => 'published', 'published_at' => $batch->published_at ?? now(), 'skipped' => $skipped])->save();
        ActivityEntry::record('publish.batch_published', Tenant::query()->find($batch->tenant_id), $batch, after: self::counts($batch) + ['skipped' => $skipped], kind: 'system');
    }

    // ------------------------------------------------------------------ helpers

    private static function locked(Tenant $company, int $batchId): PublishBatch
    {
        $batch = PublishBatch::query()->where('tenant_id', $company->id)->whereKey($batchId)->lockForUpdate()->first();
        abort_unless($batch, 404);

        return $batch;
    }

    private static function counts(PublishBatch $batch): array
    {
        return ['number' => $batch->number, 'added' => $batch->added, 'changed' => $batch->changed, 'removed' => $batch->removed];
    }

    /** A database message without addresses, users or passwords. */
    private static function clean(Throwable $e): string
    {
        $message = preg_replace('/\(Connection: .*$/s', '', $e->getMessage()) ?? '';
        $message = preg_replace("/'[^']*'@'[^']*'/", 'the database user', $message) ?? '';

        return trim($message) !== '' ? trim($message) : class_basename($e);
    }

    private static function fail(string $message, string $field = 'batch'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
