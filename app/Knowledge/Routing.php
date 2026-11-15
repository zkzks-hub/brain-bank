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

    /** The cards waiting for this person, in queue order. */
    public static function queue(Membership $membership): Builder
    {
        $topics = self::topicsFor($membership);

        return Card::query()->where('tenant_id', $membership->tenant_id)->waiting()
            ->whereIn('topic', $topics === [] ? ['--'] : $topics)->queued();
    }

    /** @return list<string> T1 to T7 */
    public static function topicKeys(): array
    {
        return array_keys(Permissions::GROUPS['topics'][2]);
    }

    /** @return list<array{switches: list<string>, department: ?string}> active members who hold R1 */
    private static function reviewers(int $tenant): array
    {
        return Membership::query()->where('tenant_id', $tenant)->where('status', 'active')
            ->with('department:id,name')->get(['id', 'department_id', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('R1'))
            ->map(fn (Membership $m) => ['switches' => $m->switches(), 'department' => $m->department?->name])
            ->values()->all();
    }
}
