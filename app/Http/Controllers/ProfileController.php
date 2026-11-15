<?php

namespace App\Http\Controllers;

use App\Access\Permissions;
use App\Ai\AccountAi;
use App\Knowledge\Numbers;
use App\Knowledge\Review;
use App\Knowledge\WeeklyEmails;
use App\Models\AiBoost;
use App\Models\ActivityEntry;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * My profile (system plan 6.1), the shell: who I am in this company, what my
 * switches let me do, my own recent activity, and the way to Security.
 * My AI shows the model, effort and budget set for me, and asks for a boost.
 * Waiting for me, My numbers and the weekly email: docs/KNOWLEDGE.md
 * "Review app, part 4". Results and points fill in as those parts are built.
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
        $reviews = Review::canReview($user, $company);

        return view('profile', [
            'active' => 'profile',
            'user' => $user,
            'company' => $company,
            'membership' => $membership,
            'switches' => $switches,
            // Waiting for me and My numbers (plan 6.1): live, for the company worked in now.
            'waiting' => $reviews ? Review::suggestions($user, $company) : null,
            'behalf' => $reviews && Review::onBehalf($user, $company),
            'numbers' => $company && ($membership || $user->is_super_admin) ? Numbers::for($user, $company) : null,
            // My points (plan 6.1, 15; docs/REWARDS.md): people of the company; the Super Admin earns none.
            'points' => $membership && ! $user->is_super_admin ? \App\Rewards\Points::totals($user, $company) : null,
            'badges' => $membership && ! $user->is_super_admin ? \App\Rewards\Badges::forPerson($user, $company) : null,
            // The weekly email: the person's own choice; the Super Admin gets none.
            'weekly' => $user->is_super_admin ? null : [
                'receives' => WeeklyEmails::memberships($user)->pluck('tenant.name')->all(),
                'next' => WeeklyEmails::next($user),
                'zone' => WeeklyEmails::timezone($user),
                'latest' => $company ? WeeklyEmails::latest($user, $company->id) : null,
            ],
            // Notifications (docs/WORK.md "Part 2"): how I am told by email, and the kinds I switched off.
            'notify' => [
                'email' => \App\Work\Notices::email($user),
                'off' => \App\Work\Notices::off($user),
                'types' => \App\Work\Notices::typesFor($user),
                'when' => \App\Work\Notices::whenLabel($user),
                'zone' => WeeklyEmails::timezone($user),
            ],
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
