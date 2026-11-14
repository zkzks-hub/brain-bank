<?php

namespace App\Http\Controllers\Account;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Http\Controllers\AccountRules;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * The account's security page (system plan 6.1, Security): change password,
 * two-step verification, open sessions, sign out everywhere else.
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

        return view('account.security', [
            'active' => 'security',
            'user' => $user,
            'sessions' => $sessions,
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
        $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
        $request->session()->regenerate();
        $ended = SignIn::endSessions($user, $request->session()->getId());
        ActivityEntry::record('access.password_changed', subject: $user, after: $ended ? ['sessions' => $ended] : []);

        return redirect()->route('account.security')->with('status', 'Password changed.'.($ended ? " Your other sessions ({$ended}) were signed out." : ''));
    }

    public function endOtherSessions(Request $request): RedirectResponse
    {
        $user = $request->user();
        $ended = SignIn::endSessions($user, $request->session()->getId());
        ActivityEntry::record('access.sessions_ended', subject: $user, after: ['sessions' => $ended]);

        return redirect()->route('account.security')->with('status', $ended
            ? "Signed out of {$ended} other ".Str::plural('session', $ended).'.'
            : 'There were no other sessions.');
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
