<?php

namespace App\Http\Controllers;

use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The second sign-in step for accounts with two-step verification: a 6-digit
 * code from the authenticator app, or one of the recovery codes. The password
 * step leaves [user id, time] in the session; it is good for 5 minutes. Five
 * wrong codes lock the code step of the account for 15 minutes, everywhere
 * (App\Auth\SignIn). A code is checked and used up with the account row
 * locked, so it cannot sign in two requests at once.
 * "Trust this browser" (App\Auth\TrustedBrowsers) is offered here.
 */
class TwoStepChallengeController extends Controller
{
    public function show(Request $request): View|RedirectResponse
    {
        $user = $this->pending($request);

        return $user ? view('auth.two-step', ['trustDays' => TrustedBrowsers::daysFor($user)]) : $this->restart();
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->pending($request);
        if (! $user) {
            return $this->restart();
        }
        if ($locked = SignIn::codeLockMessage($user)) {
            return $this->locked($request, $user, $locked);
        }

        $method = SignIn::useCode($user, (string) $request->input('code'));

        if (! $method) {
            ActivityEntry::record('access.two_step_failed', subject: $user, after: ['account' => $user->email], kind: 'guest');
            if ($locked = SignIn::codeFailed($user)) {
                return $this->locked($request, $user, $locked);
            }

            return back()->withErrors(['code' => 'That code did not work. Check the app and try again; codes change every 30 seconds.']);
        }

        SignIn::complete($request, $user, $method);
        if ($request->boolean('trust')) {
            TrustedBrowsers::trust($request, $user);
        }

        return redirect()->intended('/');
    }

    private function pending(Request $request): ?User
    {
        [$id, $since] = (array) $request->session()->get(SignIn::PENDING) + [null, 0];
        if (! $id || now()->getTimestamp() - (int) $since > SignIn::PENDING_SECONDS) {
            return null;
        }
        $user = User::find($id);

        return $user && $user->isActive() && $user->hasTwoStep() ? $user : null;
    }

    private function locked(Request $request, User $user, string $message): RedirectResponse
    {
        $request->session()->forget(SignIn::PENDING);

        return redirect('/')->withInput(['email' => $user->email])->withErrors(['email' => $message]);
    }

    private function restart(): RedirectResponse
    {
        session()->forget(SignIn::PENDING);

        return redirect('/')->withErrors(['email' => 'The sign-in took too long. Sign in again.']);
    }
}
