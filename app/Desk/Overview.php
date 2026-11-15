<?php

namespace App\Desk;

use App\Knowledge\Queue;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\Gap;
use App\Models\Membership;
use App\Models\PublishBatch;
use App\Models\PublishWithdrawal;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Publishing\PublicCopy;
use App\Work\Tasks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The CEO desk's Overview (system plan 6.2; docs/DESK.md): how the company's
 * knowledge stands now and what its people did in the last seven days.
 *
 * - Coverage by family: facts checked of the facts found, conflicts, cards
 *   waiting and open gaps, for the families that hold an export.
 * - Activity by department and by person: review sessions, minutes and cards
 *   decided (undone decisions and skips left out, as the weekly summary).
 * - Cards waiting per person: given to them, and waiting in their topics.
 * - What went public: batches published or rolled back, and withdrawals.
 * - Tasks: the task desk's counts.
 *
 * Worked out live from the tables in a fixed number of queries, whatever the
 * company's size; nothing is stored. Advisor conversations and handoffs join
 * when the public advisor exists (S11).
 * - Points by department this month (S10 part 2), with the badges earned.
 */
final class Overview
{
    /** The period the activity and publishing parts look back over. */
    public const DAYS = 7;

    /** Families listed; the knowledge desk lists them all. */
    public const FAMILIES = 30;

    /** People listed in the activity and waiting parts; the rest are added up. */
    public const PEOPLE = 20;

    /** Who opens it: the company's CEOs and the Super Admin inside the company. */
    public static function canSee(\App\Models\User $user, ?Tenant $company): bool
    {
        return $user->managesPeopleIn($company);
    }

    /** @return array<string, mixed> */
    public static function for(Tenant $company, ?CarbonImmutable $now = null, string $zone = 'UTC'): array
    {
        $to = $now ?? CarbonImmutable::now();
        $from = $to->subDays(self::DAYS);
        // Points by department this month (S10 part 2, docs/REWARDS.md "Team points"): the month of the viewer's time zone.
        $points = \App\Rewards\Team::for($company, $to->setTimezone($zone)->startOfMonth());

        return [
            'from' => $from,
            'to' => $to,
            'coverage' => self::coverage($company),
            'activity' => self::activity($company, $from, $to),
            'waiting' => self::waiting($company),
            'public' => self::published($company, $from, $to),
            'tasks' => Tasks::counts($company),
            'points' => ['departments' => $points['departments'], 'totals' => $points['totals']],
        ];
    }

    /**
     * Coverage by family, and the totals over every family.
     *
     * @return array{families: Collection<int, array{family: CatalogFamily, products: int, facts: int, checked: int, conflicts: int, waiting: int, gaps: int}>, more: int, totals: array{facts: int, checked: int, conflicts: int, waiting: int, gaps: int}}
     */
    public static function coverage(Tenant $company): array
    {
        $tenant = $company->id;
        $all = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('current_export_id');
        $count = (clone $all)->count();
        $families = $all->orderBy('name')->orderBy('id')->limit(self::FAMILIES)->get(['id', 'tenant_id', 'name', 'current_export_id']);
        $exports = $families->pluck('current_export_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $products = $exports === [] ? collect() : CatalogItem::query()->where('tenant_id', $tenant)->whereIn('catalog_export_id', $exports)
            ->toBase()->selectRaw('catalog_export_id, count(*) as n')->groupBy('catalog_export_id')->pluck('n', 'catalog_export_id');
        // Facts of each export's products; a product in two families counts in both.
        $facts = $exports === [] ? collect() : Fact::query()->where('facts.tenant_id', $tenant)->where('facts.status', '!=', 'rejected')
            ->join('catalog_items as ci', fn ($join) => $join->on('ci.site_id', '=', 'facts.site_id')->where('ci.tenant_id', $tenant)->whereIn('ci.catalog_export_id', $exports))
            ->toBase()->selectRaw("ci.catalog_export_id as export_id, count(*) as n,
                sum(case when facts.status in ('approved', 'corrected') then 1 else 0 end) as checked,
                sum(case when facts.agreement = 'conflict' and facts.status not in ('approved', 'corrected') then 1 else 0 end) as conflicts")
            ->groupBy('ci.catalog_export_id')->get()->keyBy('export_id');
        $ids = $families->pluck('id')->all();
        $waiting = $ids === [] ? collect() : Card::query()->where('tenant_id', $tenant)->whereIn('catalog_family_id', $ids)->waiting()
            ->toBase()->selectRaw('catalog_family_id, count(*) as n')->groupBy('catalog_family_id')->pluck('n', 'catalog_family_id');
        $gaps = $ids === [] ? collect() : Gap::query()->where('tenant_id', $tenant)->whereIn('catalog_family_id', $ids)->where('status', 'open')
            ->toBase()->selectRaw('catalog_family_id, count(*) as n')->groupBy('catalog_family_id')->pluck('n', 'catalog_family_id');

        $rows = $families->map(function (CatalogFamily $family) use ($products, $facts, $waiting, $gaps) {
            $f = $facts[$family->current_export_id] ?? null;

            return [
                'family' => $family,
                'products' => (int) ($products[$family->current_export_id] ?? 0),
                'facts' => (int) ($f->n ?? 0),
                'checked' => (int) ($f->checked ?? 0),
                'conflicts' => (int) ($f->conflicts ?? 0),
                'waiting' => (int) ($waiting[$family->id] ?? 0),
                'gaps' => (int) ($gaps[$family->id] ?? 0),
            ];
        })->values();

        // The totals count each fact once, across the company (not only the families listed).
        $total = Fact::query()->where('tenant_id', $tenant)->where('status', '!=', 'rejected')->toBase()->selectRaw("count(*) as n,
            sum(case when status in ('approved', 'corrected') then 1 else 0 end) as checked,
            sum(case when agreement = 'conflict' and status not in ('approved', 'corrected') then 1 else 0 end) as conflicts")->first();

        return [
            'families' => $rows,
            'more' => max(0, $count - $families->count()),
            'totals' => [
                'facts' => (int) ($total->n ?? 0),
                'checked' => (int) ($total->checked ?? 0),
                'conflicts' => (int) ($total->conflicts ?? 0),
                'waiting' => Card::query()->where('tenant_id', $tenant)->waiting()->count(),
                'gaps' => Gap::query()->where('tenant_id', $tenant)->where('status', 'open')->count(),
            ],
        ];
    }

    /**
     * Review work in the period, by person and by department.
     *
     * @return array{people: Collection<int, array{user: int, name: string, department: string, sessions: int, minutes: int, decided: int}>, others: ?array{people: int, sessions: int, minutes: int, decided: int}, departments: Collection<int, array{name: string, people: int, sessions: int, minutes: int, decided: int}>, totals: array{people: int, members: int, sessions: int, minutes: int, decided: int}}
     */
    public static function activity(Tenant $company, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $tenant = $company->id;
        $range = [$from->toDateTimeString(), $to->toDateTimeString()];
        $sessions = ReviewSession::query()->where('tenant_id', $tenant)->where('decided', '>', 0)
            ->where('started_at', '>=', $range[0])->where('started_at', '<=', $range[1])
            ->toBase()->selectRaw('user_id, count(*) as n, coalesce(sum(seconds), 0) as seconds')->groupBy('user_id')->get()->keyBy('user_id');
        $decided = Decision::query()->where('tenant_id', $tenant)->whereNull('undone_at')->where('action', '!=', 'skip')
            ->where('created_at', '>=', $range[0])->where('created_at', '<=', $range[1])
            ->toBase()->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        $ids = $sessions->keys()->merge($decided->keys())->map(fn ($id) => (int) $id)->unique()->values()->all();
        $members = Membership::query()->where('tenant_id', $tenant)->where('status', 'active')->count();
        $memberships = $ids === [] ? collect() : Membership::query()->where('tenant_id', $tenant)->whereIn('user_id', $ids)
            ->with('department:id,name')->get(['id', 'user_id', 'department_id'])->keyBy('user_id');
        $names = $ids === [] ? collect() : \App\Models\User::query()->whereIn('id', $ids)->get(['id', 'name', 'is_super_admin'])->keyBy('id');

        $people = collect($ids)->map(function (int $id) use ($sessions, $decided, $memberships, $names) {
            $user = $names[$id] ?? null;
            $membership = $memberships[$id] ?? null;

            return [
                'user' => $id,
                'name' => $user ? ($user->is_super_admin && ! $membership ? $user->name.' (Super Admin)' : $user->name) : 'Account '.$id,
                'department' => $membership ? ($membership->department?->name ?? 'No department') : 'Outside the company',
                'membership' => $membership?->id,
                'sessions' => (int) ($sessions[$id]->n ?? 0),
                'minutes' => (int) round(((int) ($sessions[$id]->seconds ?? 0)) / 60),
                'decided' => (int) ($decided[$id] ?? 0),
            ];
        })->sortBy([['decided', 'desc'], ['minutes', 'desc'], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();

        $departments = $people->groupBy('department')->map(fn (Collection $rows, string $name) => [
            'name' => $name, 'people' => $rows->count(), 'sessions' => (int) $rows->sum('sessions'),
            'minutes' => (int) $rows->sum('minutes'), 'decided' => (int) $rows->sum('decided'),
        ])->sortBy([['decided', 'desc'], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();
        $rest = $people->slice(self::PEOPLE);

        return [
            'people' => $people->take(self::PEOPLE)->values(),
            'others' => $rest->isEmpty() ? null : ['people' => $rest->count(), 'sessions' => (int) $rest->sum('sessions'),
                'minutes' => (int) $rest->sum('minutes'), 'decided' => (int) $rest->sum('decided')],
            'departments' => $departments,
            'totals' => ['people' => $people->count(), 'members' => $members, 'sessions' => (int) $people->sum('sessions'),
                'minutes' => (int) $people->sum('minutes'), 'decided' => (int) $people->sum('decided')],
        ];
    }

    /**
     * The cards waiting now for each reviewer: given to them, and the cards of
     * their topics nobody holds (shared by everyone with the topic).
     *
     * @return array{people: Collection<int, array{user: int, name: string, department: ?string, given: int, topics: int}>, others: int, unheld: int}
     */
    public static function waiting(Tenant $company): array
    {
        $reviewers = Queue::reviewers($company->id);
        $load = Queue::workload(Card::query()->where('tenant_id', $company->id)->waiting(), $reviewers);
        $people = $reviewers->map(fn (array $r, int $id) => [
            'user' => $id, 'name' => $r['name'], 'department' => $r['department'],
            'given' => $load['people'][$id]['given'] ?? 0, 'topics' => $load['people'][$id]['topics'] ?? 0,
        ])->filter(fn (array $r) => $r['given'] + $r['topics'] > 0)
            ->sortBy([['given', 'desc'], ['topics', 'desc'], [fn ($a, $b) => strcasecmp($a['name'], $b['name'])]])->values();

        return ['people' => $people->take(self::PEOPLE)->values(), 'others' => max(0, $people->count() - self::PEOPLE), 'unheld' => $load['unheld']];
    }

    /**
     * What went public in the period, and the public copy now (null when the
     * public database cannot be reached; false when the company has none).
     *
     * @return array{batches: Collection<int, PublishBatch>, added: int, changed: int, removed: int, rolledBack: int, withdrawn: int, stats: object|false|null}
     */
    public static function published(Tenant $company, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->toDateTimeString(), $to->toDateTimeString()];
        $batches = PublishBatch::query()->where('tenant_id', $company->id)->whereIn('status', ['published', 'rolling_back', 'rolled_back'])
            ->where('published_at', '>=', $range[0])->where('published_at', '<=', $range[1])
            ->with('signer:id,name')->orderByDesc('published_at')->orderByDesc('id')->limit(10)
            ->get(['id', 'tenant_id', 'number', 'status', 'added', 'changed', 'removed', 'signed_by', 'published_at', 'rolled_back_at']);
        $sums = PublishBatch::query()->where('tenant_id', $company->id)->whereIn('status', ['published', 'rolling_back', 'rolled_back'])
            ->where('published_at', '>=', $range[0])->where('published_at', '<=', $range[1])
            ->toBase()->selectRaw('coalesce(sum(added), 0) as added, coalesce(sum(changed), 0) as changed, coalesce(sum(removed), 0) as removed')->first();

        return [
            'batches' => $batches,
            'added' => (int) ($sums->added ?? 0),
            'changed' => (int) ($sums->changed ?? 0),
            'removed' => (int) ($sums->removed ?? 0),
            'rolledBack' => PublishBatch::query()->where('tenant_id', $company->id)->whereNotNull('rolled_back_at')
                ->where('rolled_back_at', '>=', $range[0])->where('rolled_back_at', '<=', $range[1])->count(),
            'withdrawn' => PublishWithdrawal::query()->where('tenant_id', $company->id)
                ->where('created_at', '>=', $range[0])->where('created_at', '<=', $range[1])->count(),
            // The public database may be out of reach: the overview still opens and says so.
            'stats' => rescue(fn () => PublicCopy::stats($company->id) ?? false, null),
        ];
    }
}
