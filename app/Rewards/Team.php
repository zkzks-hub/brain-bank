<?php

namespace App\Rewards;

use App\Models\Membership;
use App\Models\PointsLine;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Points and badges by department and by person (S10 part 2, system plan 6.2
 * and 15; docs/REWARDS.md "Team points").
 *
 * - Department totals are the default comparison, for everyone in the
 *   company. The table by person is for the company's CEOs and the Super
 *   Admin. A ranking of people is shown to everyone only when a CEO switches
 *   it on (Badges::RANKING, off by default), and then lists only people with
 *   points this month.
 * - "This month" starts on the 1st in the viewer's time zone, so the numbers
 *   on one screen share one month.
 * - Sums of the ledger, worked out live in a fixed number of queries.
 */
final class Team
{
    /** People listed in the ranking. */
    public const RANKED = 50;

    /** The name of the group CEOs are counted in: a CEO belongs to no department. */
    public const CEO_GROUP = 'CEO';

    /**
     * @return array{departments: Collection<int, array{name: string, people: int, month: int, total: int, badges: int}>,
     *     people: Collection<int, array{user: int, membership: int, name: string, department: string, active: bool, month: int, total: int, badges: list<string>}>,
     *     totals: array{month: int, total: int, badges: int}}
     */
    public static function for(Tenant $company, CarbonImmutable $monthFrom): array
    {
        $sums = PointsLine::query()->where('tenant_id', $company->id)
            ->toBase()->selectRaw('user_id, coalesce(sum(case when created_at >= ? then points else 0 end), 0) as month, coalesce(sum(points), 0) as total',
                [$monthFrom->utc()->toDateTimeString()])
            ->groupBy('user_id')->get()->keyBy('user_id');
        // Everyone of the company now, and anyone who left with points: their points stay in their department's total.
        $memberships = Membership::query()->where('tenant_id', $company->id)
            ->where(fn ($q) => $q->where('status', 'active')->orWhereIn('user_id', $sums->keys()->all()))
            ->with(['user:id,name,is_super_admin', 'department:id,name'])->get(['id', 'user_id', 'department_id', 'level', 'status'])
            ->filter(fn (Membership $m) => $m->user && ! $m->user->is_super_admin);
        $badges = Badges::earnedBy($company, $memberships->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all());

        $people = $memberships->map(fn (Membership $m) => [
            'user' => (int) $m->user_id,
            'membership' => (int) $m->id,
            'name' => $m->user->name,
            'department' => $m->isCeo() ? self::CEO_GROUP : ($m->department?->name ?? 'No department'),
            'active' => $m->status === 'active',
            'month' => (int) ($sums[$m->user_id]->month ?? 0),
            'total' => (int) ($sums[$m->user_id]->total ?? 0),
            'badges' => $badges[(int) $m->user_id] ?? [],
        ])->sortBy([[fn ($a, $b) => strcasecmp($a['department'], $b['department'])], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();

        $departments = $people->groupBy('department')->map(fn (Collection $rows, string $name) => [
            'name' => $name,
            'people' => $rows->where('active', true)->count(),
            'month' => (int) $rows->sum('month'),
            'total' => (int) $rows->sum('total'),
            'badges' => (int) $rows->sum(fn (array $r) => count($r['badges'])),
        ])->sortBy([['month', 'desc'], ['total', 'desc'], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();

        return [
            'departments' => $departments,
            'people' => $people,
            'totals' => ['month' => (int) $people->sum('month'), 'total' => (int) $people->sum('total'),
                'badges' => (int) $people->sum(fn (array $r) => count($r['badges']))],
        ];
    }

    /**
     * The ranking of people this month: active people with points, most first,
     * with their place (equal points share a place).
     *
     * @param  Collection<int, array<string, mixed>>  $people  from for()
     * @return Collection<int, array<string, mixed>>
     */
    public static function ranking(Collection $people): Collection
    {
        $ranked = $people->filter(fn (array $p) => $p['active'] && $p['month'] > 0)
            ->sortBy([['month', 'desc'], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();
        $place = 0;
        $last = null;

        return $ranked->take(self::RANKED)->map(function (array $p, int $i) use (&$place, &$last) {
            if ($p['month'] !== $last) {
                $place = $i + 1;
                $last = $p['month'];
            }

            return $p + ['place' => $place];
        });
    }
}
