<?php

namespace App\Knowledge;

use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The review queue of a company on the knowledge desk (system plan A10;
 * docs/KNOWLEDGE.md "Knowledge desk, part 3"): who each waiting card reaches,
 * each reviewer's load, and giving cards to one person or back to the
 * topic's people.
 *
 * Who gives cards: the Super Admin, the company's CEOs, and anyone with C4
 * "Assign tasks to other people" (Queue::canAssign).
 */
final class Queue
{
    /** Cards one press gives at most; the rest are given by pressing again. */
    public const ASSIGN_MAX = 500;

    /** Cards ticked on one page at most. */
    public const PICK_MAX = 200;

    public const NOTE_MAX = 255;

    public static function canAssign(User $user, Tenant $company): bool
    {
        return $user->managesPeopleIn($company) || $user->holds('C4', $company);
    }

    /**
     * The people a card can be given to: active members of the company who
     * may review cards (R1), with the topics that reach them.
     *
     * @return Collection<int, array{user: int, name: string, department: ?string, own: list<string>, topics: list<string>}> by user id
     */
    public static function reviewers(int $tenant): Collection
    {
        $map = Routing::map($tenant)['topics'];
        $orphans = array_keys(array_filter($map, fn (array $t) => $t['outside']));

        return Membership::query()->where('tenant_id', $tenant)->where('status', 'active')
            ->with(['user:id,name', 'department:id,name'])->get(['id', 'user_id', 'department_id', 'permissions', 'status'])
            ->filter(fn (Membership $m) => $m->allows('R1') && $m->user)
            ->map(function (Membership $m) use ($orphans) {
                $own = array_values(array_intersect(Routing::topicKeys(), $m->switches()));

                return [
                    'user' => (int) $m->user_id, 'name' => (string) $m->user->name, 'department' => $m->department?->name,
                    'own' => $own, 'topics' => array_values(array_intersect(Routing::topicKeys(), array_merge($own, $orphans))),
                ];
            })
            ->sortBy(fn (array $r) => mb_strtolower($r['name']))->keyBy('user');
    }

    /**
     * How many of the cards in $query reach each reviewer (given to them, plus
     * the unheld cards of their topics), and how many nobody holds.
     *
     * @param  Collection<int, array{user: int, topics: list<string>}>  $reviewers
     * @return array{people: array<int, array{given: int, topics: int, changed: int}>, unheld: int}
     */
    public static function workload(Builder $query, Collection $reviewers): array
    {
        $holders = $reviewers->keys()->all();
        $given = (clone $query)->whereIn('assignee_id', $holders === [] ? [0] : $holders)
            ->selectRaw("assignee_id, count(*) as n, sum(case when status = 'changed' then 1 else 0 end) as c")->groupBy('assignee_id')
            ->toBase()->get()->keyBy('assignee_id');
        $byTopic = (clone $query)->where(fn ($q) => Routing::unheld($q, $holders))
            ->selectRaw("topic, count(*) as n, sum(case when status = 'changed' then 1 else 0 end) as c")->groupBy('topic')
            ->toBase()->get()->keyBy('topic');

        $people = [];
        foreach ($reviewers as $id => $r) {
            $mine = $byTopic->only($r['topics']);
            $people[$id] = [
                'given' => (int) ($given[$id]->n ?? 0),
                'topics' => (int) $mine->sum('n'),
                'changed' => (int) ($given[$id]->c ?? 0) + (int) $mine->sum('c'),
            ];
        }

        return ['people' => $people, 'unheld' => (int) $byTopic->sum('n')];
    }

    /**
     * Give the waiting cards of $cards to one reviewer, or back to the topic's
     * people ($to null). Locked, in one transaction, with one entry in the
     * activity log.
     *
     * @return array{given: int, more: int}
     */
    public static function assign(Tenant $company, User $actor, Builder $cards, ?int $to, ?string $note, array $context = []): array
    {
        $reviewers = self::reviewers($company->id);
        if ($to !== null && ! $reviewers->has($to)) {
            throw ValidationException::withMessages(['assignee' => 'Pick someone of '.$company->name.' who may review cards.']);
        }
        $note = trim((string) $note);
        $note = $to !== null && $note !== '' ? mb_substr($note, 0, self::NOTE_MAX) : null;

        return DB::transaction(function () use ($company, $actor, $cards, $to, $note, $reviewers, $context) {
            $scope = (clone $cards)->where('tenant_id', $company->id)->waiting()->when($to === null, fn ($q) => $q->whereNotNull('assignee_id'))
                ->when($to !== null, fn ($q) => $q->where(fn ($q) => Routing::notOwn($q, $to))); // never a person's own added statement
            $ids = (clone $scope)->orderBy('lane')->orderBy('id')->limit(self::ASSIGN_MAX + 1)->lockForUpdate()->pluck('id')->all();
            $more = max(0, count($ids) - self::ASSIGN_MAX);
            $ids = array_slice($ids, 0, self::ASSIGN_MAX);
            if ($ids === []) {
                return ['given' => 0, 'more' => 0];
            }
            $first = count($ids) === 1 ? Card::query()->where('tenant_id', $company->id)->find($ids[0]) : null;
            $before = $first?->assignee_id ? ($reviewers[$first->assignee_id]['name'] ?? User::query()->whereKey($first->assignee_id)->value('name')) : null;

            Card::query()->where('tenant_id', $company->id)->whereIn('id', $ids)->update([
                'assignee_id' => $to, 'assigned_by' => $to === null ? null : $actor->id, 'assigned_at' => $to === null ? null : now(),
                'assign_note' => $note, 'updated_at' => now(),
            ]);

            // Cards that were tasks (forwarded, on the board) follow: given to the person, or back to the topic's people (docs/WORK.md).
            \App\Work\Tasks::cardsGiven($company, $ids, $to, $actor);

            $after = ['assignee' => $to === null ? 'The topic\'s people' : $reviewers[$to]['name']] + ($note !== null ? ['with_note' => true] : []);
            if ($first) {
                ActivityEntry::record('knowledge.card_assigned', $company, $first, before: ['assignee' => $before ?? 'The topic\'s people'], after: $after);
            } else {
                ActivityEntry::record('knowledge.cards_assigned', $company, after: $after + ['cards' => count($ids)] + $context);
            }

            return ['given' => count($ids), 'more' => $more];
        });
    }
}
