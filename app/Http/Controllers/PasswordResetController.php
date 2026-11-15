<?php

namespace App\Http\Controllers;

use App\Auth\KnownBrowsers;
use App\Auth\SignIn;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Illuminate\View\View;

/**
 * "Forgot your password?": an emailed link (Laravel's password broker: token
 * hashed, single use, 60 minutes). The reply is the same, and takes the same
 * time, for any email. Setting the new password ends every session of the
 * account, opens its sign-in locks for new browsers and for the code step,
 * and makes this a known browser of the account (App\Auth\KnownBrowsers), so
 * the owner can sign in from here even while strangers keep failing.
 */
class PasswordResetController extends Controller
{
    public const SENT = 'If an account uses this email, a link to set a new password is on its way. It works for 60 minutes.';

    public function request(): View
    {
        return view('auth.forgot-password');
    }

    public function send(Request $request): RedirectResponse
    {
        $email = SignIn::normalise($request->input('email'));
        $request->merge(['email' => $email]);
        $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);

        $key = 'password-link:'.SignIn::network($request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withInput()->withErrors(['email' => 'Too many requests. Wait '.RateLimiter::availableIn($key).' seconds and try again.']);
        }
        RateLimiter::hit($key, 60);

        (new Timebox)->call(function () use ($email) {
            $status = Password::sendResetLink(['email' => $email, 'status' => 'active']);
            if ($status === Password::RESET_LINK_SENT) {
                $account = User::where('email', $email)->first();
                ActivityEntry::record('access.password_link_sent', subject: $account, after: ['account' => $email], kind: 'guest');
            }
        }, (int) config('auth.timebox_duration'));

        return redirect()->route('password.request')->with('status', self::SENT);
    }

    public function edit(Request $request, string $token): View
    {
        return view('auth.reset-password', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function update(Request $request): RedirectResponse
    {
        $request->merge(['email' => SignIn::normalise($request->input('email'))]);
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => AccountRules::password(),
        ]);

        $status = Password::reset(
            ['email' => $data['email'], 'status' => 'active', 'token' => $data['token'],
                'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function (User $user, string $password) use ($request) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                SignIn::endSessions($user);
                SignIn::unlock($user->email, $user);
                KnownBrowsers::remember($request, $user->email);
                ActivityEntry::record('access.password_reset', subject: $user, actor: $user);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            return back()->withInput($request->only('email'))
                ->withErrors(['password' => 'This link is no longer valid. Ask for a new one from the sign-in page.']);
        }

        return redirect('/')->withInput(['email' => $data['email']])->with('status', 'Password changed. Sign in with the new password.');
    }
}
