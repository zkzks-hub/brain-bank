<?php

namespace App\Knowledge;

use App\Models\Review as Decision;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * "My numbers" on a profile (system plan 6.1; docs/KNOWLEDGE.md "Review app,
 * part 4"): one person's work in one company, this week, this month and all
 * time, counted live from the review tables. Weeks start on Monday and months
 * on the 1st, in the person's own time zone (WeeklyEmails::timezone).
 *
 * - Sessions: review sessions with at least one card done. Minutes: time spent on cards.
 * - Cards decided: approved, corrected, not true, kept internal, forwarded.
 *   Undone decisions do not count. Skipped cards are counted apart.
 * - Conflicts resolved: decisions that settled a card where sources disagreed.
 * - Statements added: statements of the person's added texts sent for review.
 * - Test questions asked: questions the person put to the advisor test.
 *
 * Five small queries, each on an index that starts with the company and the person.
 */
final class Numbers
{
    public const PERIODS = ['week' => 'This week', 'month' => 'This month', 'all' => 'All time'];

    public const ROWS = [
        'sessions' => 'Sessions',
        'minutes' => 'Minutes',
        'decided' => 'Cards decided',
        'approved' => 'Approved',
        'corrected' => 'Corrected',
        'conflicts' => 'Conflicts resolved',
        'rejected' => 'Not true',
        'internal' => 'Kept internal',
        'forwarded' => 'Forwarded',
        'skipped' => 'Skipped',
        'added' => 'Statements added',
        'tests' => 'Test questions asked',
    ];

    /** Rows shown indented under "Cards decided". */
    public const PARTS = ['approved', 'corrected', 'conflicts', 'rejected', 'internal', 'forwarded'];

    /** Decision action => number. */
    private const ACTIONS = ['approve' => 'approved', 'correct' => 'corrected', 'reject' => 'rejected', 'internal' => 'internal', 'forward' => 'forwarded', 'skip' => 'skipped'];

    /**
     * @return array{periods: array<string, array{label: string, from: ?CarbonImmutable}>, numbers: array<string, array<string, int>>, timezone: string}
     */
    public static function for(User $user, Tenant $company, ?CarbonInterface $now = null): array
    {
        $zone = WeeklyEmails::timezone($user);
        $local = CarbonImmutable::instance($now ?? now())->setTimezone($zone);
        // Period starts in UTC, as the tables store their times.
        $from = [
            'week' => $local->startOfWeek(CarbonInterface::MONDAY)->utc(),
            'month' => $local->startOfMonth()->utc(),
        ];
        $numbers = array_fill_keys(array_keys(self::ROWS), ['week' => 0, 'month' => 0, 'all' => 0]);
        $sums = fn (string $column) => "sum(case when {$column} >= ? then 1 else 0 end) as week, sum(case when {$column} >= ? then 1 else 0 end) as month, count(*) as total";
        $bind = [$from['week']->toDateTimeString(), $from['month']->toDateTimeString()];
        $put = function (string $key, ?object $row) use (&$numbers) {
            if ($row) {
                $numbers[$key]['week'] += (int) $row->week;
                $numbers[$key]['month'] += (int) $row->month;
                $numbers[$key]['all'] += (int) $row->total;
            }
        };

        $sessions = DB::table('review_sessions')->where('tenant_id', $company->id)->where('user_id', $user->id)->where('decided', '>', 0)
            ->selectRaw($sums('started_at').', sum(case when started_at >= ? then seconds else 0 end) as week_seconds, sum(case when started_at >= ? then seconds else 0 end) as month_seconds, sum(seconds) as seconds', [...$bind, ...$bind])
            ->first();
        $put('sessions', $sessions);
        foreach (['week' => 'week_seconds', 'month' => 'month_seconds', 'all' => 'seconds'] as $period => $column) {
            $numbers['minutes'][$period] = (int) round(((int) ($sessions->{$column} ?? 0)) / 60);
        }

        $decisions = DB::table('reviews')->join('cards', fn ($join) => $join->on('cards.id', '=', 'reviews.card_id')->on('cards.tenant_id', '=', 'reviews.tenant_id'))
            ->where('reviews.tenant_id', $company->id)->where('reviews.user_id', $user->id)->whereNull('reviews.undone_at')
            ->selectRaw("reviews.action, cards.kind = 'conflict' as conflict, ".$sums('reviews.created_at'), $bind)
            ->groupBy('reviews.action', 'conflict')->get();
        foreach ($decisions as $row) {
            $key = self::ACTIONS[$row->action] ?? null;
            if (! $key) {
                continue;
            }
            $put($key, $row);
            if ($key !== 'skipped') {
                $put('decided', $row);
            }
            if ($row->conflict && in_array($row->action, Decision::SETTLING, true)) {
                $put('conflicts', $row);
            }
        }

        $put('added', DB::table('addition_statements')
            ->join('additions', fn ($join) => $join->on('additions.id', '=', 'addition_statements.addition_id')->on('additions.tenant_id', '=', 'addition_statements.tenant_id'))
            ->where('additions.tenant_id', $company->id)->where('additions.user_id', $user->id)->whereNotNull('addition_statements.card_id')
            ->selectRaw($sums('coalesce(additions.sent_at, addition_statements.created_at)'), $bind)->first());

        $put('tests', DB::table('test_cases')->where('tenant_id', $company->id)->where('asked_by', $user->id)
            ->selectRaw($sums('created_at'), $bind)->first());

        return [
            'periods' => ['week' => ['label' => self::PERIODS['week'], 'from' => $from['week']->setTimezone($zone)],
                'month' => ['label' => self::PERIODS['month'], 'from' => $from['month']->setTimezone($zone)],
                'all' => ['label' => self::PERIODS['all'], 'from' => null]],
            'numbers' => $numbers,
            'timezone' => $zone,
        ];
    }

    /** Nothing done yet in this company: the table would be all zeros. */
    public static function empty(array $result): bool
    {
        return collect($result['numbers'])->every(fn (array $row) => $row['all'] === 0);
    }
}
