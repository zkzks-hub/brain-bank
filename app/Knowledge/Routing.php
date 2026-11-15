<?php

namespace App\Knowledge;

use App\Access\Permissions;
use App\Models\Card;
use App\Models\Membership;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a card reaches (system plan 5.3 and 5.6): the people of the company who
 * may review cards (switch R1) and hold the card's topic. Departments set
 * those topics by default (Site Engineer T1 T2 T3, Sales T4 T5 T6, Tech
 * Support T3 T5 T7), so a card reaches the department that owns its topic.
 *
 * Fallback: when nobody holds a topic, its cards go to every reviewer of the
 * company and are marked "outside department", so a small team never blocks
 * the queue. Worked out from the current people each time, so a change of
 * department or switches counts at once.
 *
 * A card given to one person (cards.assignee_id, the review queue A10) reaches
 * that person only, whatever its topic. When that person can no longer review
 * cards (left, paused, lost R1), the card goes back to its topic's people.
 */
final class Routing
{
    /**
     * Where each topic's cards go.
     *
     * @return array{reviewers: int, topics: array<string, array{people: int, departments: list<string>, outside: bool, nobody: bool}>}
     */
    public static function map(int $tenant): array
    {
        $reviewers = self::reviewers($tenant);
        $topics = [];
        foreach (self::topicKeys() as $topic) {
            $holders = array_filter($reviewers, fn (array $r) => in_array($topic, $r['switches'], true));
            $departments = array_values(array_unique(array_filter(array_map(fn (array $r) => $r['department'], $holders))));
            sort($departments);
            $topics[$topic] = [
                'people' => $holders ? count($holders) : count($reviewers),
                'departments' => $departments,
                'outside' => ! $holders && $reviewers,
                'nobody' => ! $reviewers,
            ];
        }

        return ['reviewers' => count($reviewers), 'topics' => $topics];
    }

    /**
     * The topics whose cards reach this person: their own, plus the topics
     * nobody in the company holds. None without R1 or when not active.
     *
     * @return list<string>
     */
    public static function topicsFor(Membership $membership): array
    {
        if (! $membership->allows('R1')) {
            return [];
        }
        $own = array_values(array_intersect(self::topicKeys(), $membership->switches()));
        $map = self::map($membership->tenant_id)['topics'];
        $orphans = array_keys(array_filter($map, fn (array $t) => $t['outside']));

        return array_values(array_intersect(self::topicKeys(), array_merge($own, $orphans)));
    }

    /** The cards waiting for this person, in queue order: the ones given to them, and the ones of their topics nobody holds. */
    public static function queue(Membership $membership): Builder
    {
        $query = Card::query()->where('tenant_id', $membership->tenant_id)->waiting();
        if (! $membership->allows('R1')) {
            return $query->whereRaw('0 = 1')->queued();
        }

        return self::reaching($query, $membership->user_id, self::topicsFor($membership), self::holderIds($membership->tenant_id))->queued();
    }

    /**
     * Narrow cards to the ones that reach one reviewer: given to them, or in
     * $topics and not held by another reviewer.
     *
     * @param  list<string>  $topics
     * @param  list<int>  $holders  the users who may hold cards (holderIds)
     */
    public static function reaching(Builder $query, int $userId, array $topics, array $holders): Builder
    {
        return $query->where(fn ($q) => $q->where('assignee_id', $userId)
            ->orWhere(fn ($q) => $q->whereIn('topic', $topics === [] ? ['--'] : $topics)->where(fn ($q) => self::unheld($q, $holders))));
    }

    /** Cards nobody holds: not given to anyone, or given to someone who can no longer review cards. */
    public static function unheld($query, array $holders)
    {
        return $query->whereNull('assignee_id')->orWhereNotIn('assignee_id', $holders === [] ? [0] : $holders);
    }

    /** @return list<int> the users who may hold cards in the company: active members with R1 */
    public static function holderIds(int $tenant): array
    {
        return array_values(array_unique(array_map(fn (array $r) => $r['user'], self::reviewers($tenant))));
    }

    /** @return list<string> T1 to T7 */
    public static function topicKeys(): array
    {
        return array_keys(Permissions::GROUPS['topics'][2]);
    }

    /** @return list<array{user: int, switches: list<string>, department: ?string}> active members who hold R1 */
    private static function reviewers(int $tenant): array
    {
        return Membership::query()->where('tenant_id', $tenant)->where('status', 'active')
            ->with('department:id,name')->get(['id', 'user_id', 'department_id', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('R1'))
            ->map(fn (Membership $m) => ['user' => (int) $m->user_id, 'switches' => $m->switches(), 'department' => $m->department?->name])
            ->values()->all();
    }
}
