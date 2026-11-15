<?php

namespace App\Http\Controllers;

use App\Knowledge\WeeklyEmails;
use App\Tenancy\Workspace;
use App\Work\WeeklySummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The weekly summary (system plan 7, "Views"; docs/WORK.md "Part 2"): for the
 * company worked in, its CEOs and the Super Admin; for the platform, the
 * Super Admin. Weeks in the reader's time zone, the last WeeklySummary::WEEKS
 * full weeks. Anyone else gets "not found".
 */
class SummaryController extends Controller
{
    public function forCompany(Request $request): View
    {
        $user = $request->user();
        $company = Workspace::current()?->tenant;
        abort_unless($company && $user->managesPeopleIn($company), 404);
        [$zone, $week, $weeks, $from, $to] = $this->week($request);

        return view('activity.summary', [
            'active' => 'activity',
            'platform' => false,
            'company' => $company,
            'zone' => $zone, 'week' => $week, 'weeks' => $weeks,
            'numbers' => WeeklySummary::company($company, $from, $to),
            'tasks' => \App\Work\Tasks::counts($company),
        ]);
    }

    public function forPlatform(Request $request): View
    {
        [$zone, $week, $weeks, $from, $to] = $this->week($request);

        return view('activity.summary', [
            'active' => 'platform-activity',
            'platform' => true,
            'company' => null,
            'zone' => $zone, 'week' => $week, 'weeks' => $weeks,
            'all' => WeeklySummary::platform($from, $to),
        ]);
    }

    /** @return array{0: string, 1: string, 2: array<string, string>, 3: CarbonImmutable, 4: CarbonImmutable} */
    private function week(Request $request): array
    {
        $zone = WeeklyEmails::timezone($request->user());
        $weeks = WeeklySummary::weeks($zone);
        $wanted = $request->query('week');
        $week = WeeklySummary::parseWeek(is_string($wanted) ? $wanted : null, $zone) ?? array_key_first($weeks);
        [$from, $to] = WeeklySummary::range($week, $zone);

        return [$zone, $week, $weeks, $from, $to];
    }
}
