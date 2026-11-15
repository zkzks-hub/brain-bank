<?php

namespace App\Knowledge;

use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\Fact;
use App\Models\FactEvent;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\Policy;
use App\Publishing\PublicCopy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What people decide about facts on the knowledge desk (S6, system plan
 * screens A7 and A8; docs/KNOWLEDGE.md "Knowledge desk"):
 *
 * - approve: what the sources say is right (K1);
 * - correct: the company's own value, with the reason (K1);
 * - reject: not true for this product, with the reason (K1);
 * - back to review: undo a decision (K1);
 * - make public, with the reason (K3; only an approved or corrected fact;
 *   the publish gate of S9 checks the signed policy again);
 * - keep internal: anyone who can see the fact (system plan 5.4, "always on");
 * - bulk approval of manufacturer specs (K2), and its undo.
 *
 * Each decision is one transaction on the locked fact: the fact, a line in
 * its history (FactEvent), the fact's review card settled or re-opened, and
 * an entry in the activity log. The reason is kept in the fact's history
 * only, not in the activity log.
 */
final class FactDesk
{
    public const REASON_MAX = 500;

    /** Facts one bulk approval takes at most; the rest are approved by pressing again. */
    public const BULK_MAX = 2000;

    /** Facts ticked on one page at most. */
    public const PICK_MAX = 200;

    /** Who opens the knowledge desk: the Super Admin, the company's CEOs, and anyone with a knowledge switch. */
    public static function canSee(User $user, ?Tenant $tenant): bool
    {
        if (! $tenant) {
            return false;
        }
        if ($user->managesPeopleIn($tenant)) {
            return true;
        }
        foreach (['K1', 'K2', 'K3', 'K4', 'K5'] as $switch) {
            if ($user->holds($switch, $tenant)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Facts a bulk approval may take: manufacturer specs nobody decided on,
     * whose sources do not disagree and whose best source is the
     * manufacturer's page or datasheet, not only the company's own page.
     */
    public static function bulkScope(Builder $query): Builder
    {
        return $query->where('kind', 'spec')->where('status', 'draft')->whereIn('agreement', ['single', 'agree'])
            ->where('top_rank', '>=', 2);
    }

    /** Can this fact be taken by a bulk approval? */
    public static function bulkEligible(Fact $fact): bool
    {
        return $fact->kind === 'spec' && $fact->status === 'draft' && in_array($fact->agreement, ['single', 'agree'], true) && $fact->top_rank >= 2;
    }

    /**
     * Approve, correct, reject or send back one fact.
     *
     * @param  array{value?: ?string, unit?: ?string, reason?: ?string}  $input
     * @param  array<string, mixed>  $context  added to the activity log entry (the review app: the card and the session)
     * @return string what happened, for the person
     *
     * @throws ValidationException
     */
    public static function decide(Fact $fact, User $actor, Tenant $company, string $action, array $input = [], array $context = []): string
    {
        $reason = self::reason($input['reason'] ?? null);

        return DB::transaction(function () use ($fact, $actor, $company, $action, $input, $reason, $context) {
            $fact = self::locked($fact, $company);
            $before = self::seen($fact);
            $now = now();

            switch ($action) {
                case 'approve':
                    if ($fact->agreement === 'none') {
                        self::fail('reason', 'No source says this any more. Correct it with the true value, or reject it.');
                    }
                    if ($fact->status === 'approved' && ! $fact->isCorrected()) {
                        self::fail('reason', 'This fact is approved already.');
                    }
                    $fact->forceFill(['status' => 'approved', 'own_value' => null, 'own_unit' => null, 'reviewed_by' => $actor->id, 'reviewed_at' => $now]);
                    $event = 'approved';
                    $message = 'Approved: '.$fact->attribute.' is '.$fact->current().'.';
                    break;

                case 'correct':
                    $value = trim((string) ($input['value'] ?? ''));
                    $unit = trim((string) ($input['unit'] ?? ''));
                    $unit = $unit === '' ? null : $unit;
                    if ($value === '') {
                        self::fail('value', 'Write the true value.');
                    }
                    if (mb_strlen($value) > 500 || ($unit !== null && mb_strlen($unit) > 40)) {
                        self::fail('value', 'The value can have at most 500 characters and the unit 40.');
                    }
                    if ($reason === null) {
                        self::fail('reason', 'Say why, so the next person understands the correction.');
                    }
                    if ($value === $fact->value && $unit === ($fact->unit === '' ? null : $fact->unit)) {
                        self::fail('value', 'That is what the sources say. Approve the fact instead.');
                    }
                    if ($fact->status === 'corrected' && $value === $fact->own_value && $unit === $fact->own_unit) {
                        self::fail('value', 'The fact already has this value.');
                    }
                    $fact->forceFill(['status' => 'corrected', 'own_value' => $value, 'own_unit' => $unit, 'reviewed_by' => $actor->id, 'reviewed_at' => $now]);
                    $event = 'corrected';
                    $message = 'Corrected: '.$fact->attribute.' is now '.$fact->current().'.';
                    break;

                case 'reject':
                    if ($reason === null) {
                        self::fail('reason', 'Say why this is not true for the product.');
                    }
                    if ($fact->status === 'rejected') {
                        self::fail('reason', 'This fact is rejected already.');
                    }
                    $fact->forceFill(['status' => 'rejected', 'own_value' => null, 'own_unit' => null, 'visibility' => 'internal',
                        'reviewed_by' => $actor->id, 'reviewed_at' => $now]);
                    $event = 'rejected';
                    $message = 'Rejected: '.$fact->attribute.' is no longer used.';
                    break;

                case 'draft':
                    if ($fact->status === 'draft') {
                        self::fail('reason', 'Nobody has reviewed this fact yet.');
                    }
                    $fact->forceFill(['status' => 'draft', 'own_value' => null, 'own_unit' => null, 'visibility' => 'internal',
                        'reviewed_by' => null, 'reviewed_at' => null]);
                    $event = 'back_to_draft';
                    $message = 'Sent back for review.';
                    break;

                default:
                    throw new \InvalidArgumentException("Unknown fact decision {$action}.");
            }

            $fact->save();
            self::history($fact, $event, $actor, $before, self::seen($fact), $reason, null, $now);
            $event === 'back_to_draft' ? self::reopenCards($company->id, [$fact->id], $now) : self::settleCards($company->id, [$fact->id], $now);
            ActivityEntry::record('knowledge.fact_'.$event, $company, $fact, before: self::logged($before),
                after: self::logged(self::seen($fact)) + ['with_reason' => $reason !== null] + $context, actor: $actor);

            return $message;
        });
    }

    /**
     * Make a fact public or keep it internal.
     *
     * @throws ValidationException
     */
    public static function visibility(Fact $fact, User $actor, Tenant $company, string $to, ?string $reason): string
    {
        $reason = self::reason($reason);

        return DB::transaction(function () use ($fact, $actor, $company, $to, $reason) {
            $fact = self::locked($fact, $company);
            if ($fact->visibility === $to) {
                self::fail('reason', $to === 'public' ? 'This fact is public already.' : 'This fact is internal already.');
            }
            if ($to === 'public') {
                if (! in_array($fact->status, Fact::SETTLED, true)) {
                    self::fail('reason', 'Only an approved or corrected fact can be made public.');
                }
                if ($reason === null) {
                    self::fail('reason', 'Say why this may be shown to customers.');
                }
                // Inside the signed policy only (switch K3): the policy names the kinds that may be public.
                if (! in_array($fact->kind, Policy::publicKinds($company), true)) {
                    self::fail('reason', Policy::current($company)
                        ? 'The signed policy keeps '.mb_strtolower(Statement::KINDS[$fact->kind] ?? $fact->kind).' facts internal.'
                        : 'The policy table is not signed yet, so no fact can be made public.');
                }
            }
            $before = self::seen($fact);
            $now = now();
            $held = $fact->held_internal_at !== null;
            // Making it public lifts a reviewer's hold; the history line says so (the form warned first).
            $fact->forceFill(['visibility' => $to] + ($to === 'public' ? ['held_internal_by' => null, 'held_internal_at' => null] : []))->save();
            $event = $to === 'public' ? 'made_public' : 'made_internal';
            if ($to === 'public' && $held) {
                $reason = mb_substr('Lifts a reviewer\'s request to keep it internal. '.$reason, 0, self::REASON_MAX);
            }
            self::history($fact, $event, $actor, $before, self::seen($fact), $reason, null, $now);
            ActivityEntry::record('knowledge.fact_'.$event, $company, $fact, before: ['visibility' => $before['visibility']],
                after: ['visibility' => $to, 'with_reason' => $reason !== null], actor: $actor);

            return $to === 'public'
                ? 'Public: it may be published once the publish batch is signed.'
                : 'Internal: it is never shown outside the company.';
        });
    }

    /**
     * Approve, in one go, the manufacturer specs of a list: the ticked ids, or
     * every fact the query holds (at most BULK_MAX, oldest first). Facts the
     * bulk approval may not take are left alone.
     *
     * @return array{approved: int, more: int, batch: ?string}
     */
    public static function bulkApprove(Tenant $company, User $actor, Builder $query, array $context = []): array
    {
        return DB::transaction(function () use ($company, $actor, $query, $context) {
            $scope = self::bulkScope($query->where('tenant_id', $company->id));
            $ids = (clone $scope)->orderBy('id')->limit(self::BULK_MAX)->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            if ($ids === []) {
                return ['approved' => 0, 'more' => 0, 'batch' => null];
            }
            $batch = (string) Str::uuid();
            $now = now();
            $events = [];
            foreach (array_chunk($ids, 500) as $chunk) {
                $facts = Fact::query()->where('tenant_id', $company->id)->whereIn('id', $chunk)->get(['id', 'value', 'unit', 'agreement', 'sources']);
                Fact::query()->where('tenant_id', $company->id)->whereIn('id', $chunk)
                    ->update(['status' => 'approved', 'reviewed_by' => $actor->id, 'reviewed_at' => $now, 'updated_at' => $now]);
                foreach ($facts as $fact) {
                    $events[] = self::row($company->id, $fact->id, 'bulk_approved', $actor->id, $batch,
                        ['status' => 'draft'], ['value' => $fact->shown(), 'status' => 'approved'], null, $now);
                }
            }
            foreach (array_chunk($events, 500) as $chunk) {
                FactEvent::query()->insert($chunk);
            }
            self::settleCards($company->id, $ids, $now);
            $more = (clone $scope)->count();
            ActivityEntry::record('knowledge.facts_bulk_approved', $company, after: ['facts' => count($ids), 'batch' => $batch] + $context);

            return ['approved' => count($ids), 'more' => $more, 'batch' => $batch];
        });
    }

    /**
     * Undo a bulk approval: its facts go back for review, except those that
     * changed since (another decision, or the sources moved): they are left
     * as they are.
     *
     * @return array{undone: int, kept: int}
     */
    public static function undoBulk(Tenant $company, User $actor, string $batch): array
    {
        return DB::transaction(function () use ($company, $actor, $batch) {
            $approvals = FactEvent::query()->where('tenant_id', $company->id)->where('batch', $batch)->where('action', 'bulk_approved')
                ->pluck('id', 'fact_id');
            if ($approvals->isEmpty()) {
                return ['undone' => 0, 'kept' => 0];
            }
            $now = now();
            $undo = [];
            foreach ($approvals->chunk(500, true) as $chunk) {
                $later = FactEvent::query()->where('tenant_id', $company->id)->whereIn('fact_id', $chunk->keys())
                    ->selectRaw('fact_id, max(id) as last')->groupBy('fact_id')->pluck('last', 'fact_id');
                $still = Fact::query()->where('tenant_id', $company->id)->whereIn('id', $chunk->keys())->where('status', 'approved')
                    ->lockForUpdate()->pluck('id');
                foreach ($still as $id) {
                    if ((int) ($later[$id] ?? 0) === (int) $chunk[$id]) {
                        $undo[] = (int) $id;
                    }
                }
            }
            $events = [];
            foreach (array_chunk($undo, 500) as $chunk) {
                Fact::query()->where('tenant_id', $company->id)->whereIn('id', $chunk)
                    ->update(['status' => 'draft', 'reviewed_by' => null, 'reviewed_at' => null, 'updated_at' => $now]);
                foreach ($chunk as $id) {
                    $events[] = self::row($company->id, $id, 'bulk_undone', $actor->id, $batch, ['status' => 'approved'], ['status' => 'draft'], null, $now);
                }
            }
            foreach (array_chunk($events, 500) as $chunk) {
                FactEvent::query()->insert($chunk);
            }
            self::reopenCards($company->id, $undo, $now);
            if ($undo !== []) {
                PublicCopy::recheck($company->id, $undo);
            }
            $kept = $approvals->count() - count($undo);
            ActivityEntry::record('knowledge.facts_bulk_undone', $company, after: ['facts' => count($undo), 'kept' => $kept, 'batch' => $batch]);

            return ['undone' => count($undo), 'kept' => $kept];
        });
    }

    /**
     * A reviewer says the fact is true but for staff only (the review app's
     * "Keep internal"): it becomes internal if it was public, and carries a
     * hold that the desk shows before anyone makes it public again. Runs in
     * the caller's transaction; the caller logs the decision.
     *
     * @return int the history line written
     */
    public static function hold(Fact $fact, User $actor, Tenant $company, string $reason): int
    {
        $reason = self::reason($reason) ?? 'Keep internal.';

        return DB::transaction(function () use ($fact, $actor, $company, $reason) {
            $fact = self::locked($fact, $company);
            $before = self::seen($fact);
            $now = now();
            $fact->forceFill(['visibility' => 'internal', 'held_internal_by' => $actor->id, 'held_internal_at' => $now])->save();
            self::history($fact, 'held_internal', $actor, $before, self::seen($fact), $reason, null, $now);

            return self::lastEvent($fact);
        });
    }

    /** The review fields of a fact, as a decision found them (an undo puts them back). */
    public static function snapshot(Fact $fact): array
    {
        return [
            'status' => $fact->status, 'own_value' => $fact->own_value, 'own_unit' => $fact->own_unit,
            'reviewed_by' => $fact->reviewed_by, 'reviewed_at' => $fact->reviewed_at?->toIso8601String(),
            'visibility' => $fact->visibility, 'held_internal_by' => $fact->held_internal_by,
            'held_internal_at' => $fact->held_internal_at?->toIso8601String(),
        ];
    }

    /**
     * Undo a review decision: put the fact back as it was, but only when
     * nothing happened to it since ($expected is the last history line the
     * decision wrote). Writes a history line and logs nothing (the caller does).
     *
     * @return ?int the history line written, or null when the fact moved on
     */
    public static function restore(Fact $fact, User $actor, Tenant $company, array $state, int $expected): ?int
    {
        return DB::transaction(function () use ($fact, $actor, $company, $state, $expected) {
            $fact = self::locked($fact, $company);
            if (self::lastEvent($fact) !== $expected) {
                return null;
            }
            $before = self::seen($fact);
            $now = now();
            $fact->forceFill(array_intersect_key($state, array_flip(['status', 'own_value', 'own_unit', 'reviewed_by', 'reviewed_at', 'visibility',
                'held_internal_by', 'held_internal_at'])))->save();
            self::history($fact, 'review_undone', $actor, $before, self::seen($fact), null, null, $now);

            return self::lastEvent($fact);
        });
    }

    /** The id of the fact's last history line. */
    public static function lastEvent(Fact $fact): int
    {
        return (int) FactEvent::query()->where('tenant_id', $fact->tenant_id)->where('fact_id', $fact->id)->max('id');
    }

    /** What the history keeps of a fact. */
    public static function seen(Fact $fact): array
    {
        return [
            'value' => $fact->shown(), 'own' => $fact->isCorrected() ? Fact::join($fact->own_value, $fact->own_unit) : null,
            'agreement' => $fact->agreement, 'status' => $fact->status, 'visibility' => $fact->visibility,
        ];
    }

    private static function locked(Fact $fact, Tenant $company): Fact
    {
        return Fact::query()->where('tenant_id', $company->id)->whereKey($fact->id)->lockForUpdate()->firstOrFail();
    }

    private static function history(Fact $fact, string $action, User $actor, array $before, array $after, ?string $reason, ?string $batch, $now): void
    {
        // Only the fields that differ, so the history reads as what changed.
        $changed = array_keys(array_filter($after, fn ($v, $k) => ($before[$k] ?? null) !== $v, ARRAY_FILTER_USE_BOTH));
        $keep = array_flip(array_merge($changed, ['value']));
        FactEvent::query()->insert(self::row($fact->tenant_id, $fact->id, $action, $actor->id, $batch,
            array_intersect_key($before, $keep), array_intersect_key($after, $keep), $reason, $now));
        // A public fact that may no longer be shown, or whose value moved, leaves the public copy after this decision.
        if (($before['visibility'] ?? null) === 'public' || ($after['visibility'] ?? null) === 'public') {
            PublicCopy::recheck((int) $fact->tenant_id, [(int) $fact->id]);
        }
    }

    private static function row(int $tenant, int $factId, string $action, ?int $user, ?string $batch, ?array $before, ?array $after, ?string $reason, $now): array
    {
        return ['tenant_id' => $tenant, 'fact_id' => $factId, 'action' => $action, 'user_id' => $user, 'batch' => $batch,
            'before' => $before === null ? null : json_encode($before), 'after' => $after === null ? null : json_encode($after),
            'reason' => $reason, 'created_at' => $now];
    }

    /** The activity log keeps the review fields, not the values (they are in the fact's history). */
    private static function logged(array $seen): array
    {
        return array_intersect_key($seen, array_flip(['status', 'visibility']));
    }

    /** A fact decided on the desk: its waiting review card is done. */
    private static function settleCards(int $tenant, array $factIds, $now): void
    {
        foreach (array_chunk($factIds, 500) as $chunk) {
            Card::query()->where('tenant_id', $tenant)->whereIn('card_key', array_map([Cards::class, 'key'], $chunk))->whereIn('status', Card::WAITING)
                ->update(['status' => 'done', 'reviewed_at' => $now, 'note' => 'Decided on the knowledge desk.', 'updated_at' => $now]);
        }
    }

    /** A decision undone: the fact's review card waits again. */
    private static function reopenCards(int $tenant, array $factIds, $now): void
    {
        foreach (array_chunk($factIds, 500) as $chunk) {
            Card::query()->where('tenant_id', $tenant)->whereIn('card_key', array_map([Cards::class, 'key'], $chunk))->where('status', 'done')
                ->update(['status' => 'open', 'reviewed_at' => null, 'opened_at' => $now, 'note' => 'Sent back for review from the knowledge desk.', 'updated_at' => $now]);
        }
    }

    private static function reason(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            self::fail('reason', 'The reason can have at most '.self::REASON_MAX.' characters.');
        }

        return $reason;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
