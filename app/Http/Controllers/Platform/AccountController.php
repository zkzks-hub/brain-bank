<?php

namespace App\Http\Controllers\Platform;

use App\Auth\SignIn;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Every account on the platform (A2): its companies, status, two-step and
 * last sign-in. Disable and enable the account everywhere, and reset two-step
 * verification for a lost phone. Super Admin only (route).
 */
class AccountController extends Controller
{
    public function index(Request $request): View
    {
        $status = in_array($request->query('status'), ['active', 'disabled'], true) ? $request->query('status') : null;
        $search = trim(mb_substr((string) $request->query('q'), 0, 100));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $accounts = User::query()
            ->when($status, fn ($query) => $query->where('status', $status))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('name', 'like', $like)->orWhere('email', 'like', $like)))
            ->with(['memberships' => fn ($query) => $query->with('tenant:id,name')->orderBy('id')])
            ->orderBy('name')->orderBy('id')
            ->cursorPaginate(50)->withQueryString();

        return view('platform.accounts.index', [
            'active' => 'accounts',
            'accounts' => $accounts,
            'filters' => ['status' => $status, 'q' => $search],
            'trustDays' => \App\Auth\TrustedBrowsers::platformDays(),
            'trustedCount' => \App\Models\TrustedBrowser::query()->live()->count(),
        ]);
    }

    public function show(User $account): View
    {
        return view('platform.accounts.show', [
            'active' => 'accounts',
            'account' => $account->load(['memberships' => fn ($query) => $query->with(['tenant:id,name', 'department'])->orderBy('id')]),
            'activity' => ActivityEntry::query()->where('user_id', $account->id)->with(['user', 'tenant'])->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    /** Disable, never delete (system plan 5.7): sessions and password links end at once (User::booted). */
    public function disable(Request $request, User $account): RedirectResponse
    {
        $this->refuseSuperAdmin($account, 'disable');
        if ($account->isActive()) {
            $account->forceFill(['status' => 'disabled'])->save();
            ActivityEntry::record('account.disabled', subject: $account, after: ['account' => $account->email]);
        }

        return redirect()->route('platform.accounts.show', $account)->with('status', "{$account->name} can no longer sign in. Their history is kept.");
    }

    public function enable(Request $request, User $account): RedirectResponse
    {
        if (! $account->isActive()) {
            $account->forceFill(['status' => 'active'])->save();
            ActivityEntry::record('account.enabled', subject: $account, after: ['account' => $account->email]);
        }

        return redirect()->route('platform.accounts.show', $account)->with('status', "{$account->name} can sign in again.");
    }

    /** For a lost phone, as `php artisan brainbank:reset-two-step`. Accounts that need it set it up again at the next sign-in. */
    public function resetTwoStep(Request $request, User $account): RedirectResponse
    {
        if ($account->is($request->user())) {
            throw ValidationException::withMessages(['account' => 'Change your own two-step verification on your Security page.']);
        }

        $account->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        $ended = SignIn::endSessions($account);
        ActivityEntry::record('access.two_step_reset', subject: $account, after: array_filter(['account' => $account->email, 'sessions' => $ended]));

        return redirect()->route('platform.accounts.show', $account)->with('status', "Two-step verification is off for {$account->name}; their sessions ended.");
    }

    private function refuseSuperAdmin(User $account, string $what): void
    {
        if ($account->is_super_admin) {
            throw ValidationException::withMessages(['account' => "The Super Admin account cannot be {$what}d here."]);
        }
    }
}
