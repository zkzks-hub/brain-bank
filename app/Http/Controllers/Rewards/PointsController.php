<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Knowledge\WeeklyEmails;
use App\Rewards\Badges;
use App\Rewards\Points;
use App\Rewards\Team;
use Carbon\CarbonImmutable;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Points and badges (S10, system plan 6.2 and 15; docs/REWARDS.md).
 *
 * - Everyone in the company: their own points, this month and in all, their
 *   badges with the next one within reach, the points by department, their
 *   ledger lines with what each was for and why one was taken back, and the
 *   ranking of people when a CEO switched it on.
 * - CEOs and the Super Admin inside the company: also every line of the
 *   company (one person or all), points and badges by person, the point
 *   values, the badge thresholds and the ranking switch, and taking a line
 *   back with a reason.
 *
 * Outside a company, or without a membership there, "not found".
 */
class PointsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $company = $this->workspace($request);
        $manages = Points::canManage($user, $company);

        $people = $manages ? Membership::query()->where('tenant_id', $company->id)->with('user:id,name')->get()
            ->pluck('user')->filter()->sortBy(fn (User $u) => mb_strtolower($u->name))->values() : collect();
        $person = $user;
        if ($manages) {
            $asked = $request->query('person');
            $person = is_string($asked) && ctype_digit($asked) && strlen($asked) < 19 ? $people->firstWhere('id', (int) $asked) : null;
        }
        $before = $request->query('before');
        $before = is_string($before) && ctype_digit($before) && strlen($before) < 19 ? (int) $before : null;
        $page = Points::lines($company, $person, $before);
        // The team tables: on the company's page (a manager not looking at one person) and on a member's own page.
        $team = $person === null || ! $manages
            ? Team::for($company, CarbonImmutable::now()->setTimezone(WeeklyEmails::timezone($user))->startOfMonth()) : null;
        $ranking = Badges::ranking($company);

        return view('points.index', [
            'active' => $manages ? 'points' : 'profile',
            'company' => $company,
            'manages' => $manages,
            'person' => $person,
            'people' => $people,
            'own' => $person && $person->id === $user->id,
            'totals' => $person ? Points::totals($person, $company) : null,
            'lines' => $page['lines'],
            'more' => $page['more'],
            'before' => $before,
            'values' => $manages ? Points::values($company) : null,
            'thresholds' => Badges::thresholds($company),
            // The Super Admin earns no badges, so has none to show.
            'badges' => $person && ! $person->is_super_admin ? Badges::forPerson($person, $company) : null,
            'team' => $team,
            'ranking' => $ranking,
            'ranked' => $team && $ranking ? Team::ranking($team['people']) : null,
        ]);
    }

    public function values(Request $request): RedirectResponse
    {
        $company = $this->workspace($request);
        abort_unless(Points::canManage($request->user(), $company), 404);
        $changed = Points::saveValues($company, $request->user(), $request->only(array_keys(Points::RULES + Points::LIMITS)));

        return redirect()->to(route('points').'#values')->with('status', $changed === 0
            ? 'Nothing changed.'
            : 'Saved. The new values count from now on; points already earned stay as they are.');
    }

    public function badges(Request $request): RedirectResponse
    {
        $company = $this->workspace($request);
        abort_unless(Points::canManage($request->user(), $company), 404);
        $input = $request->only(array_keys(Badges::BADGES));
        $input[Badges::RANKING] = $request->input(Badges::RANKING);
        $changed = Badges::saveSettings($company, $request->user(), $input);

        return redirect()->to(route('points').'#badge-settings')->with('status', $changed === 0
            ? 'Nothing changed.'
            : 'Saved. New thresholds count from the next result; badges already earned stay.');
    }

    public function takeBack(Request $request, int $line): RedirectResponse
    {
        $company = $this->workspace($request);
        abort_unless(Points::canManage($request->user(), $company), 404);
        $taken = Points::takeBack($company, $request->user(), $line, $request->input('reason'));

        return back()->with('status', 'Taken back: '.abs($taken->points).' '.(abs($taken->points) === 1 ? 'point' : 'points').' from '.($taken->user?->name ?? 'this person').'.');
    }

    /** The company worked in now, for its people and the Super Admin. */
    private function workspace(Request $request): Tenant
    {
        $company = Workspace::current()?->tenant;
        $user = $request->user();
        abort_unless($company && ($user->is_super_admin || $user->membershipIn($company)), 404);

        return $company;
    }
}
