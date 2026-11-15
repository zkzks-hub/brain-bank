<?php

namespace App\Http\Controllers\Account;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use App\Http\Controllers\AccountRules;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\TrustedBrowser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The account's security page (system plan 6.1, Security): change password,
 * two-step verification, open sessions, sign out everywhere else, and the
 * browsers trusted to skip sign-in (App\Auth\TrustedBrowsers).
 */
class SecurityController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $current = $request->session()->getId();

        $sessions = SignIn::sessions()
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->limit(50)
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($row) => (object) [
                'current' => hash_equals((string) $row->id, $current),
                'device' => self::device((string) $row->user_agent),
                'ip' => $row->ip_address,
                'last_active' => now()->setTimestamp((int) $row->last_activity),
            ]);

        $thisBrowser = TrustedBrowsers::current($request, $user);
        $trusted = $user->trustedBrowsers()->live()->orderByDesc('last_used_at')->orderByDesc('id')
            ->limit(TrustedBrowsers::MAX_PER_ACCOUNT)->get();

        return view('account.security', [
            'active' => 'security',
            'user' => $user,
            'sessions' => $sessions,
            'trusted' => $trusted,
            'thisBrowser' => $thisBrowser?->id,
            'trustedSession' => $request->session()->has(TrustedBrowsers::SESSION) ? $thisBrowser : null,
            'trustDays' => TrustedBrowsers::daysFor($user),
            'codesLeft' => RecoveryCodes::left($user),
            'signedInAt' => now()->setTimestamp((int) $request->session()->get(SignIn::SIGNED_IN_AT, now()->getTimestamp())),
            'sessionHours' => intdiv(SignIn::maxSeconds($user), 3600),
        ]);
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('password', [
            'current_password' => ['required', 'string', 'current_password'],
            'password' => [...AccountRules::password(), 'different:current_password'],
        ], ['current_password.current_password' => 'That is not your current password.', 'password.different' => 'Choose a password you have not used here.']);

        $user = $request->user();
        $trusted = $user->trustedBrowsers()->count();
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save(); // forgets trusted browsers (User::booted)
        TrustedBrowsers::detach($request, passwordChecked: true);
        $request->session()->regenerate();
        $ended = SignIn::endSessions($user, $request->session()->getId());
        ActivityEntry::record('access.password_changed', subject: $user, after: array_filter(['sessions' => $ended, 'browsers' => $trusted]));

        return redirect()->route('account.security')->with('status', 'Password changed.'
            .($ended ? " Your other sessions ({$ended}) were signed out." : '')
            .($trusted ? ' No browser is trusted any more; tick "Trust this browser" at your next sign-in.' : ''));
    }

    public function endOtherSessions(Request $request): RedirectResponse
    {
        $user = $request->user();
        $ended = SignIn::endSessions($user, $request->session()->getId());
        // Otherwise the other trusted browsers would sign themselves in again.
        $forgotten = TrustedBrowsers::forgetAll($user, keep: TrustedBrowsers::current($request, $user));
        ActivityEntry::record('access.sessions_ended', subject: $user, after: ['sessions' => $ended] + array_filter(['browsers' => $forgotten]));

        return redirect()->route('account.security')->with('status', ($ended
            ? "Signed out of {$ended} other ".Str::plural('session', $ended).'.'
            : 'There were no other sessions.')
            .($forgotten ? " {$forgotten} other trusted ".Str::plural('browser', $forgotten).' forgotten.' : ''));
    }

    /** Stop trusting one of your browsers. That browser is signed out on its next request. */
    public function forgetBrowser(Request $request, int $browser): RedirectResponse
    {
        $user = $request->user();
        $row = TrustedBrowser::query()->whereKey($browser)->where('user_id', $user->id)->firstOrFail();
        $isThis = (bool) TrustedBrowsers::current($request, $user)?->is($row);
        TrustedBrowsers::forget($request, $user, $row);
        ActivityEntry::record('access.browser_forgotten', subject: $user, after: ['device' => $row->label]);

        return redirect()->route('account.security')->with('status', match (true) {
            ! $isThis => "{$row->label} is no longer trusted and was signed out.",
            self::pastLimit($request, $user) => 'This browser is no longer trusted. Sign in again with your password and code.',
            default => 'This browser is no longer trusted. You stay signed in for now; next time it asks for your password and code.',
        });
    }

    /** Stop trusting every browser, this one included. */
    public function forgetAllBrowsers(Request $request): RedirectResponse
    {
        $user = $request->user();
        $count = TrustedBrowsers::forgetAll($user);
        TrustedBrowsers::detach($request);
        if ($count) {
            ActivityEntry::record('access.browsers_forgotten', subject: $user, after: ['browsers' => $count]);
        }

        return redirect()->route('account.security')->with('status', match (true) {
            ! $count => 'No browser was trusted.',
            self::pastLimit($request, $user) => "No browser is trusted any more ({$count} forgotten). Sign in again with your password and code.",
            default => "No browser is trusted any more ({$count} forgotten). Browsers that were signed in by trust were signed out.",
        });
    }

    /** This session, no longer trusted, is past the ordinary time limit: AccountGuard ends it on the next request. */
    private static function pastLimit(Request $request, $user): bool
    {
        return now()->getTimestamp() - (int) $request->session()->get(SignIn::SIGNED_IN_AT) > SignIn::maxSeconds($user);
    }

    /** "Chrome on Windows", from the browser's own description. Good enough to recognise a device. */
    public static function device(string $agent): string
    {
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') || str_contains($agent, 'CriOS/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $system = match (true) {
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS X') || str_contains($agent, 'Macintosh') => 'Mac',
            str_contains($agent, 'Linux') => 'Linux',
            default => null,
        };

        return $system ? "{$browser} on {$system}" : $browser;
    }
}
