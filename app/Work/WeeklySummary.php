<?php

namespace App\Work;

use App\Models\ActivityEntry;
use App\Models\Membership;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The weekly summary for the Super Admin and the CEO (system plan 7, "Views";
 * docs/WORK.md "Part 2"): for one week, sign-ins, review sessions, cards
 * decided by person, lockouts, and approvals made in under three seconds.
 * Read from the activity log, the review sessions and the decisions; nothing
 * is stored. A week is an ISO week in the reader's time zone.
 *
 * - Sign-ins and lockouts belong to no company in the log: they count for a
 *   company when the account is one of its people (any status).
 * - Sessions count when at least one card was decided in them (as My numbers).
 * - Decisions undone are left out; skips are counted apart.
 */
final class WeeklySummary
{
    /** Weeks the summary page offers, back from the last full one. */
    public const WEEKS = 12;

    /** Decisions per person shown; the rest are added up in one line. */
    public const PEOPLE = 50;

    /** The last full ISO week before $now, in $zone: "2026-W46". */
    public static function lastWeek(string $zone, ?\DateTimeInterface $now = null): string
    {
        return CarbonImmutable::instance($now ?? now())->setTimezone($zone)->subWeek()->isoFormat('GGGG-[W]WW');
    }

    /** A week as given in an address, when it is one of the weeks offered; else null. */
    public static function parseWeek(?string $week, string $zone): ?string
    {
        if (! is_string($week) || ! preg_match('/^\d{4}-W\d{2}$/', $week)) {
            return null;
        }

        return in_array($week, array_keys(self::weeks($zone)), true) ? $week : null;
    }

    /**
     * The weeks to choose from, newest first: "2026-W46" => "9 to 15 Nov 2026".
     *
     * @return array<string, string>
     */
    public static function weeks(string $zone, ?\DateTimeInterface $now = null): array
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone($zone)->startOfWeek();
        $weeks = [];
        for ($i = 1; $i <= self::WEEKS; $i++) {
            $start = $local->subWeeks($i);
            $weeks[$start->isoFormat('GGGG-[W]WW')] = self::label($start);
        }

        return $weeks;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the week's start and end (exclusive), in UTC */
    public static function range(string $week, string $zone): array
    {
        [$year, $number] = array_map('intval', explode('-W', $week));
        $start = CarbonImmutable::now($zone)->setISODate($year, $number, 1)->startOfDay();

        return [$start->utc(), $start->addWeek()->utc()];
    }

    public static function label(CarbonImmutable $start): string
    {
        $end = $start->addDays(6);

        return $start->format('j').($start->month === $end->month ? '' : ' '.$start->format('M')).' to '.$end->format('j M Y');
    }

    /**
     * One company's week.
     *
     * @return array{signIns: int, signInPeople: int, sessions: int, sessionPeople: int, minutes: int, decided: int, skipped: int, fast: int, fastPeople: int, lockouts: int, lockedAccounts: int, people: Collection<int, array{user: int, name: string, decided: int, approve: int, correct: int, reject: int, internal: int, forward: int, fast: int}>, others: ?array{people: int, decided: int, fast: int}}
     */
    public static function company(Tenant $company, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $members = Membership::query()->where('tenant_id', $company->id)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $range = [$from->toDateTimeString(), $to->toDateTimeString()];

        $signIns = $members === [] ? null : ActivityEntry::query()->whereNull('tenant_id')->whereIn('user_id', $members)
            ->where('action', 'access.signed_in')->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
            ->toBase()->selectRaw('count(*) as n, count(distinct user_id) as people')->first();
        $lockouts = $members === [] ? null : ActivityEntry::query()->whereNull('tenant_id')->where('subject_type', 'account')
            ->whereIn('subject_id', $members)->where('action', 'access.locked_out')->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
            ->toBase()->selectRaw('count(*) as n, count(distinct subject_id) as accounts')->first();
        $sessions = ReviewSession::query()->where('tenant_id', $company->id)->where('decided', '>', 0)
            ->where('started_at', '>=', $range[0])->where('started_at', '<', $range[1])
            ->toBase()->selectRaw('count(*) as n, count(distinct user_id) as people, coalesce(sum(seconds), 0) as seconds')->first();

        $rows = Decision::query()->where('tenant_id', $company->id)->whereNull('undone_at')
            ->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
            ->groupBy('user_id')->toBase()->selectRaw("user_id,
                sum(case when action <> 'skip' then 1 else 0 end) as decided,
                sum(case when action = 'skip' then 1 else 0 end) as skipped,
                sum(case when action = 'approve' then 1 else 0 end) as approve,
                sum(case when action = 'correct' then 1 else 0 end) as correct,
                sum(case when action = 'reject' then 1 else 0 end) as reject,
                sum(case when action = 'internal' then 1 else 0 end) as internal,
                sum(case when action = 'forward' then 1 else 0 end) as forward,
                sum(case when fast then 1 else 0 end) as fast")->get();
        $names = User::query()->whereIn('id', $rows->pluck('user_id'))->pluck('name', 'id');
        $people = $rows->filter(fn ($r) => (int) $r->decided > 0)->map(fn ($r) => [
            'user' => (int) $r->user_id, 'name' => (string) ($names[$r->user_id] ?? 'Account '.$r->user_id),
            'decided' => (int) $r->decided, 'approve' => (int) $r->approve, 'correct' => (int) $r->correct,
            'reject' => (int) $r->reject, 'internal' => (int) $r->internal, 'forward' => (int) $r->forward, 'fast' => (int) $r->fast,
        ])->sortBy([['decided', 'desc'], ['name', 'asc']])->values();
        $rest = $people->slice(self::PEOPLE);

        return [
            'signIns' => (int) ($signIns->n ?? 0), 'signInPeople' => (int) ($signIns->people ?? 0),
            'sessions' => (int) ($sessions->n ?? 0), 'sessionPeople' => (int) ($sessions->people ?? 0),
            'minutes' => (int) round(((int) ($sessions->seconds ?? 0)) / 60),
            'decided' => (int) $rows->sum('decided'), 'skipped' => (int) $rows->sum('skipped'),
            'fast' => (int) $rows->sum('fast'), 'fastPeople' => $rows->filter(fn ($r) => (int) $r->fast > 0)->count(),
            'lockouts' => (int) ($lockouts->n ?? 0), 'lockedAccounts' => (int) ($lockouts->accounts ?? 0),
            'people' => $people->take(self::PEOPLE)->values(),
            'others' => $rest->isEmpty() ? null : ['people' => $rest->count(), 'decided' => (int) $rest->sum('decided'), 'fast' => (int) $rest->sum('fast')],
        ];
    }

    /**
     * Every company's week, for the Super Admin, plus lockouts of accounts in no company.
     *
     * @return array{companies: Collection<int, array{company: Tenant, numbers: array}>, platformLockouts: int}
     */
    public static function platform(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $companies = Tenant::query()->orderBy('name')->get()
            ->map(fn (Tenant $t) => ['company' => $t, 'numbers' => self::company($t, $from, $to)])->values();
        $range = [$from->toDateTimeString(), $to->toDateTimeString()];
        $platformLockouts = ActivityEntry::query()->whereNull('tenant_id')->where('action', 'access.locked_out')
            ->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
            ->where(fn ($q) => $q->whereNull('subject_id')->orWhereNotIn('subject_id', Membership::query()->select('user_id')))->count();

        return ['companies' => $companies, 'platformLockouts' => $platformLockouts];
    }

    /** The short line on the bell and in the email. */
    public static function line(array $n): string
    {
        $plural = fn (int $count, string $one, string $many) => number_format($count).' '.($count === 1 ? $one : $many);

        return implode(' · ', [
            $plural($n['signIns'], 'sign-in', 'sign-ins'),
            $plural($n['sessions'], 'review session', 'review sessions'),
            $plural($n['decided'], 'card decided', 'cards decided'),
            $plural($n['lockouts'], 'lockout', 'lockouts'),
            $plural($n['fast'], 'fast approval', 'fast approvals').' (under '.\App\Knowledge\Review::FAST_SECONDS.' s)',
        ]);
    }
}
