<?php

namespace App\Http\Controllers;

use App\Access\Permissions;
use App\Ai\AccountAi;
use App\Models\AiBoost;
use App\Models\ActivityEntry;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * My profile (system plan 6.1), the shell: who I am in this company, what my
 * switches let me do, my own recent activity, and the way to Security.
 * My AI shows the model, effort and budget set for me, and asks for a boost.
 * Numbers, results and points fill in as those parts are built.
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

        $ai = $membership ? AccountAi::settings($membership) : null;

        return view('profile', [
            'active' => 'profile',
            'user' => $user,
            'company' => $company,
            'membership' => $membership,
            'switches' => $switches,
            // My AI (plan 6.1, 8.7): my model and effort, my budget this month, my boosts and requests.
            'ai' => $ai,
            'aiBudget' => $membership ? AccountAi::budget($membership, $ai) : null,
            'aiSpent' => $membership ? AccountAi::spent($membership) : 0.0,
            'aiMode' => AccountAi::mode(),
            'boosts' => $membership ? AiBoost::query()->where('membership_id', $membership->id)
                ->where(fn ($q) => $q->where('status', 'requested')->orWhere(fn ($q) => $q->live()))
                ->with(['membership.user', 'decider'])->orderByDesc('id')->get() : collect(),
            // My own entries: in this company, plus sign-in and security entries, which belong to no company.
            'activity' => ActivityEntry::query()->where('user_id', $user->id)
                ->where(fn ($query) => $company ? $query->where('tenant_id', $company->id)->orWhereNull('tenant_id') : $query->whereNull('tenant_id'))
                ->with(['user', 'tenant'])->orderByDesc('id')->limit(15)->get(),
        ]);
    }
}
