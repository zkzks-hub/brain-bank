<?php

namespace App\Http\Controllers;

use App\Auth\SignIn;
use App\Knowledge\WeeklyEmails;
use App\Models\ActivityEntry;
use App\Models\User;
use App\Models\WeeklyEmail;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The weekly email (docs/KNOWLEDGE.md "Review app, part 4"):
 *
 * - The sign-in link. Opening it shows a button; only pressing it signs in.
 *   Mail scanners that open links ahead of the reader use up nothing. It
 *   works once, for WeeklyEmails::LINK_HOURS hours, while the account and its
 *   membership are active. It replaces the password only: an account with
 *   two-step verification still gives its code. It opens Review in the
 *   company of the email.
 * - Stopping the email from its link, without signing in: a signed address
 *   that shows a button, and takes mail apps' one-click POST (RFC 8058).
 * - The person's choice on My profile: on or off, day, hour, time zone.
 */
class WeeklyEmailController extends Controller
{
    public function link(Request $request, string $token): View|Response|RedirectResponse
    {
        $row = WeeklyEmails::findByToken($token);
        $user = $row ? $this->linkUser($row) : null;
        if (! $user) {
            return $this->closed();
        }
        if ($signedIn = $request->user()) {
            if ($signedIn->is($user)) {
                $request->session()->put(Workspace::SESSION_KEY, $row->tenant_id);

                return redirect()->route('review');
            }

            return response()->view('auth.weekly-link', ['row' => $row, 'user' => $user, 'token' => $token, 'other' => $signedIn], 409);
        }

        return view('auth.weekly-link', ['row' => $row, 'user' => $user, 'token' => $token, 'other' => null]);
    }

    public function signIn(Request $request, string $token): RedirectResponse|Response
    {
        if ($request->user()) {
            return redirect()->route('weekly-link.show', $token);
        }
        $found = WeeklyEmails::findByToken($token);
        if (! $found) {
            return $this->closed();
        }

        $user = DB::transaction(function () use ($found) {
            $row = WeeklyEmail::query()->whereKey($found->id)->lockForUpdate()->first();
            $user = $row ? $this->linkUser($row) : null;
            if (! $user) {
                return null;
            }
            $row->forceFill(['link_used_at' => now(), 'token_hash' => null])->save();
            ActivityEntry::record('access.link_used', subject: $user, after: ['account' => $user->email, 'link' => 'weekly email'], actor: $user);

            return $user;
        });
        if (! $user) {
            return $this->closed();
        }

        $request->session()->put(Workspace::SESSION_KEY, $found->tenant_id);
        if ($user->hasTwoStep()) {
            // The link stands for the password, not for the code.
            if ($locked = SignIn::codeLockMessage($user)) {
                return redirect('/')->withInput(['email' => $user->email])->withErrors(['email' => $locked]);
            }
            $request->session()->regenerate();
            $request->session()->put(SignIn::PENDING, [$user->id, now()->getTimestamp()]);
            $request->session()->put('url.intended', route('review'));

            return redirect()->route('two-step.challenge');
        }

        SignIn::complete($request, $user, 'weekly email link');

        return redirect()->route('review');
    }

    public function stopPage(Request $request, User $user): View
    {
        return view('auth.weekly-stop', ['user' => $user, 'stopped' => ! $user->weekly_email, 'done' => false]);
    }

    /** The button on the page, or a mail app's one-click unsubscribe (no session, no CSRF token: the signature is the proof). */
    public function stop(Request $request, User $user): View|Response
    {
        if ($user->weekly_email) {
            $user->forceFill(['weekly_email' => false])->save();
            ActivityEntry::record('account.weekly_email_changed', subject: $user, before: ['weekly_email' => 'on'],
                after: ['weekly_email' => 'off', 'from' => 'the link in the email'], actor: $user);
        }

        return $request->input('List-Unsubscribe') === 'One-Click'
            ? response('', 204)
            : view('auth.weekly-stop', ['user' => $user, 'stopped' => true, 'done' => true]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'weekly_email' => ['required', 'boolean'],
            'weekly_day' => ['required', 'integer', Rule::in(array_keys(WeeklyEmails::DAYS))],
            'weekly_hour' => ['required', 'integer', 'between:0,23'],
            'timezone' => ['required', 'string', 'max:64', fn ($attribute, $value, $fail) => WeeklyEmails::validZone((string) $value) ? null : $fail('Choose a time zone from the list.')],
        ], [
            'weekly_day.*' => 'Choose a day.',
            'weekly_hour.*' => 'Choose an hour.',
            'timezone.required' => 'Choose a time zone.',
        ]);
        $data['weekly_email'] = (bool) $data['weekly_email'];
        $data['weekly_day'] = (int) $data['weekly_day'];
        $data['weekly_hour'] = (int) $data['weekly_hour'];
        $before = $this->settings($user);
        $user->forceFill($data);
        $after = $this->settings($user);
        if ($before === $after) {
            return redirect()->to(route('profile').'#weekly')->with('weekly_status', 'Nothing changed.');
        }
        $user->save();
        $changed = array_keys(array_diff_assoc($after, $before));
        ActivityEntry::record('account.weekly_email_changed', subject: $user,
            before: array_intersect_key($before, array_flip($changed)), after: array_intersect_key($after, array_flip($changed)));

        return redirect()->to(route('profile').'#weekly')->with('weekly_status', $user->weekly_email
            ? 'Saved. Your next weekly email: '.$this->nextLabel($user).'.'
            : 'Saved. You get no weekly email now.');
    }

    /** @return array<string, string> the choice as the log shows it */
    private function settings(User $user): array
    {
        return [
            'weekly_email' => $user->weekly_email ? 'on' : 'off',
            'day' => WeeklyEmails::DAYS[(int) $user->weekly_day] ?? (string) $user->weekly_day,
            'hour' => sprintf('%02d:00', (int) $user->weekly_hour),
            'timezone' => WeeklyEmails::timezone($user),
        ];
    }

    private function nextLabel(User $user): string
    {
        $next = WeeklyEmails::next($user);

        return $next->format('l j F').' at '.$next->format('H:i').' ('.WeeklyEmails::zoneLabel(WeeklyEmails::timezone($user)).')';
    }

    /**
     * The account a link may sign in: the link works, the account is active,
     * still a member of the email's company, and either free of the two-step
     * rule or able to give its code.
     */
    private function linkUser(WeeklyEmail $row): ?User
    {
        if (! $row->linkUsable()) {
            return null;
        }
        $user = User::query()->find($row->user_id);
        if (! $user || ! $user->isActive() || $user->is_super_admin) {
            return null;
        }
        $active = $user->memberships()->where('tenant_id', $row->tenant_id)->where('status', 'active')->exists();
        if (! $active || ($user->requiresTwoStep() && ! $user->hasTwoStep())) {
            return null;
        }

        return $user;
    }

    /** One answer for unknown, used, replaced and expired links, so a link tells nothing about others. */
    private function closed(): Response
    {
        return response()->view('auth.weekly-link-closed', [], 410);
    }
}
