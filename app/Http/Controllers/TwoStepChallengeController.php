<?php

namespace App\Http\Controllers;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Auth\Totp;
use App\Auth\TrustedBrowsers;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The second sign-in step for accounts with two-step verification: a 6-digit
 * code from the authenticator app, or one of the recovery codes. The password
 * step leaves [user id, time] in the session; it is good for 5 minutes. Wrong
 * codes count toward the same 15-minute lock as wrong passwords.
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
        if ($minutes = SignIn::lockedFor($user->email)) {
            $request->session()->forget(SignIn::PENDING);

            return redirect('/')->withInput(['email' => $user->email])->withErrors(['email' => SignInController::lockedMessage($minutes)]);
        }

        $code = trim((string) $request->input('code'));
        $method = null;

        if (strlen($code) <= 12 && ($step = Totp::verify($user->two_factor_secret, $code, $user->two_factor_last_step)) !== null) {
            $user->forceFill(['two_factor_last_step' => $step])->save();
            $method = 'two-step';
        } elseif (RecoveryCodes::use($user, $code)) {
            $method = 'recovery code';
        }

        if (! $method) {
            ActivityEntry::record('access.two_step_failed', subject: $user, after: ['account' => $user->email], kind: 'guest');
            if (SignIn::failed($user->email, $user)) {
                $request->session()->forget(SignIn::PENDING);

                return redirect('/')->withInput(['email' => $user->email])
                    ->withErrors(['email' => SignInController::lockedMessage(SignIn::LOCK_MINUTES)]);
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

    private function restart(): RedirectResponse
    {
        session()->forget(SignIn::PENDING);

        return redirect('/')->withErrors(['email' => 'The sign-in took too long. Sign in again.']);
    }
}
