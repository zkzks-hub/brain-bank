<?php

namespace App\Http\Controllers;

use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Timebox;

/**
 * Sign-in and sign-out. Accounts come from invitations (or
 * php artisan brainbank:create-admin for the Super Admin); there is no
 * registration. Accounts with two-step verification go on to the code step.
 *
 * Every failure takes the same time and shows the same text, whether or not
 * the email has an account, and whether or not it is logged against one.
 * Five failures lock the email for 15 minutes (App\Auth\SignIn).
 */
class SignInController extends Controller
{
    private const FAILED = 'Sign-in failed. Check the email and password and try again.';

    private const MAX_PER_ADDRESS = 20;

    public function show(Request $request)
    {
        return $request->user()
            ? app(DashboardController::class)($request)
            : view('auth.sign-in');
    }

    public function store(Request $request): RedirectResponse
    {
        $email = SignIn::normalise($request->input('email'));
        $password = (string) $request->input('password');
        $addressKey = 'sign-in-ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($addressKey, self::MAX_PER_ADDRESS)) {
            $seconds = RateLimiter::availableIn($addressKey);

            return $this->failed($email, "Too many attempts from this network. Wait {$seconds} seconds and try again.");
        }
        if ($minutes = SignIn::lockedFor($email)) {
            return $this->failed($email, self::lockedMessage($minutes));
        }

        $valid = Validator::make(
            ['email' => $email, 'password' => $password],
            ['email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'string', 'max:1024']],
        )->passes();

        // The failure path (hash check, counting, logging) runs inside the timebox.
        $user = (new Timebox)->call(function (Timebox $timebox) use ($valid, $email, $password, $addressKey) {
            $account = $valid ? User::where('email', $email)->first() : null;
            if ($account && $account->isActive() && Hash::check($password, $account->password)) {
                $timebox->returnEarly();

                return $account;
            }

            RateLimiter::hit($addressKey, 60);
            if ($valid) {
                ActivityEntry::record('access.sign_in_failed', subject: $account,
                    after: $account ? ['account' => $account->email] : [], kind: 'guest');
                SignIn::failed($email, $account);
            }

            return null;
        }, (int) config('auth.timebox_duration'));

        if (! $user) {
            return ($minutes = SignIn::lockedFor($email))
                ? $this->failed($email, self::lockedMessage($minutes))
                : $this->failed($email, self::FAILED);
        }

        if ($user->hasTwoStep()) {
            $request->session()->regenerate();
            $request->session()->put(SignIn::PENDING, [$user->id, now()->getTimestamp()]);

            return redirect()->route('two-step.challenge');
        }

        SignIn::complete($request, $user);

        return redirect()->intended('/');
    }

    /** Signing out on a trusted browser also stops trusting it: the next visit asks for the password and code. */
    public function destroy(Request $request): RedirectResponse
    {
        if ($browser = TrustedBrowsers::current($request, $request->user())) {
            $browser->delete();
            ActivityEntry::record('access.browser_forgotten', subject: $request->user(), after: ['device' => $browser->label]);
        }
        ActivityEntry::record('access.signed_out');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        TrustedBrowsers::detach($request);

        return redirect('/');
    }

    public static function lockedMessage(int $minutes): string
    {
        return 'Too many failed attempts. Sign-in for this account is locked for '
            .($minutes === 1 ? '1 more minute.' : "{$minutes} more minutes.");
    }

    private function failed(string $email, string $message): RedirectResponse
    {
        return redirect('/')->withInput(['email' => $email])->withErrors(['email' => $message]);
    }
}
