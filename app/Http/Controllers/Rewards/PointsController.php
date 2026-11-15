<?php

namespace App\Http\Controllers\Rewards;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Rewards\Points;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Points (S10 part 1, system plan 15; docs/REWARDS.md).
 *
 * - Everyone in the company: their own points, this month and in all, and
 *   their ledger lines with what each was for and why one was taken back.
 * - CEOs and the Super Admin inside the company: every line of the company
 *   (one person or all), the point values, and taking a line back with a
 *   reason. Ranking and badges come with part 2.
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
