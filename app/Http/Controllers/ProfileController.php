<?php

namespace App\Http\Controllers;

use App\Access\Permissions;
use App\Models\ActivityEntry;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * My profile (system plan 6.1), the shell: who I am in this company, what my
 * switches let me do, my own recent activity, and the way to Security.
 * Numbers, results, points and the AI budget fill in as those parts are built.
 */
class ProfileController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $company = Workspace::current()?->tenant;
        $membership = $user->membershipIn($company);
        $switches = collect(Permissions::GROUPS)
            ->map(fn (array $group) => [$group[0], array_intersect_key($group[2], array_flip($membership?->switches() ?? []))])
            ->filter(fn (array $group) => $group[1] !== []);

        return view('profile', [
            'active' => 'profile',
            'user' => $user,
            'company' => $company,
            'membership' => $membership,
            'switches' => $switches,
            // My own entries: in this company, plus sign-in and security entries, which belong to no company.
            'activity' => ActivityEntry::query()->where('user_id', $user->id)
                ->where(fn ($query) => $company ? $query->where('tenant_id', $company->id)->orWhereNull('tenant_id') : $query->whereNull('tenant_id'))
                ->with(['user', 'tenant'])->orderByDesc('id')->limit(15)->get(),
        ]);
    }
}
