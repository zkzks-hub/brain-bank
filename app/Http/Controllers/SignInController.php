<?php

namespace App\Http\Controllers;

use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Sign-in and sign-out. Accounts are created by the platform owner
 * (php artisan brainbank:create-admin now, invitations in S2): there is no
 * registration and no password reset yet. Sign-in and sign-out are written to
 * the activity log as platform entries (no company).
 */
class SignInController extends Controller
{
    /** Same text for every failure, so it never tells whether an account exists. */
    private const FAILED = 'Sign-in failed. Check the email and password and try again.';

    private const MAX_PER_ACCOUNT = 5;

    private const MAX_PER_ADDRESS = 20;

    public function show(Request $request)
    {
        return $request->user()
            ? app(DashboardController::class)($request)
            : view('auth.sign-in');
    }

    public function store(Request $request): RedirectResponse
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $accountKey = 'sign-in:'.sha1($email).'|'.$request->ip();
        $addressKey = 'sign-in-ip:'.$request->ip();

        foreach ([$accountKey => self::MAX_PER_ACCOUNT, $addressKey => self::MAX_PER_ADDRESS] as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                $seconds = RateLimiter::availableIn($key);

                return $this->failed($email, "Too many attempts. Wait {$seconds} seconds and try again.");
            }
        }

        $valid = Validator::make(
            ['email' => $email, 'password' => $request->input('password')],
            ['email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'string', 'max:1024']],
        )->passes();

        $signedIn = $valid && Auth::attemptWhen(
            ['email' => $email, 'password' => (string) $request->input('password')],
            fn (User $user) => $user->isActive(),
        );

        if (! $signedIn) {
            RateLimiter::hit($accountKey, 60);
            RateLimiter::hit($addressKey, 60);

            return $this->failed($email, self::FAILED);
        }

        RateLimiter::clear($accountKey);
        $request->session()->regenerate();
        $request->user()->forceFill(['last_sign_in_at' => now()])->save();
        ActivityEntry::record('access.signed_in');

        return redirect()->intended('/');
    }

    public function destroy(Request $request): RedirectResponse
    {
        ActivityEntry::record('access.signed_out');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    private function failed(string $email, string $message): RedirectResponse
    {
        return redirect('/')->withInput(['email' => $email])->withErrors(['email' => $message]);
    }
}
