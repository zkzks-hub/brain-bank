<?php

namespace App\Http\Controllers;

use App\Knowledge\WeeklyEmails;
use App\Models\ActivityEntry;
use App\Models\Notice;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use App\Work\Notices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Notifications (B9, system plan 13.5; docs/WORK.md "Part 2"):
 *
 * - The bell's list: unread first by default, or all; mark all as read.
 * - Opening one marks it read, opens its company (a member: only while their
 *   membership there is active; the Super Admin: any), then its object.
 *   Someone else's notice is "not found".
 * - The person's choice on My profile: how they are told by email, and the
 *   kinds they switched off.
 * - Stopping the emails from their link, without signing in: a signed address
 *   that shows a button and takes mail apps' one-click POST (RFC 8058). The
 *   bell stays.
 */
class NoticeController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        $show = $request->query('show') === 'all' ? 'all' : 'unread';

        return view('notices.index', [
            'active' => 'notices',
            'show' => $show,
            'notices' => Notices::forUser($user, $show === 'unread'),
            'unread' => Notices::unread($user),
            'when' => Notices::whenLabel($user),
        ]);
    }

    public function open(Request $request, int $notice): RedirectResponse
    {
        $user = $request->user();
        $row = Notice::query()->where('user_id', $user->id)->whereKey($notice)->firstOrFail();
        if (! $row->read_at) {
            $row->forceFill(['read_at' => now()])->save();
        }

        if ($row->tenant_id) {
            $company = Tenant::query()->find($row->tenant_id);
            $member = $company && $user->memberships()->where('tenant_id', $company->id)->where('status', 'active')->exists();
            if (! $company || (! $member && ! $user->is_super_admin)) {
                return redirect()->route('notices', ['show' => 'all'])
                    ->with('warning', 'You no longer work in that company, so this notification cannot open its page.');
            }
            if ((int) $request->session()->get(Workspace::SESSION_KEY) !== $company->id) {
                if ($user->is_super_admin) {
                    ActivityEntry::record('workspace.opened', $company, $company);
                }
                $request->session()->put(Workspace::SESSION_KEY, $company->id);
            }
        } elseif ($user->is_super_admin && str_starts_with((string) $row->link, '/platform')) {
            $request->session()->forget(Workspace::SESSION_KEY);
        }

        return redirect(Notices::target($row));
    }

    public function readAll(Request $request): RedirectResponse
    {
        $n = Notices::markAllRead($request->user());

        return redirect()->route('notices')->with('status', $n === 0 ? 'Nothing was unread.'
            : ($n === 1 ? '1 notification marked as read.' : number_format($n).' notifications marked as read.'));
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        $types = array_keys(Notices::typesFor($user));
        // The Super Admin gets no weekly email, so sets the digest's day, hour and time zone here.
        $schedule = $user->is_super_admin ? [
            'weekly_day' => ['required', 'integer', Rule::in(array_keys(WeeklyEmails::DAYS))],
            'weekly_hour' => ['required', 'integer', 'between:0,23'],
            'timezone' => ['required', 'string', 'max:64', fn ($attribute, $value, $fail) => WeeklyEmails::validZone((string) $value) ? null : $fail('Choose a time zone from the list.')],
        ] : [];
        $data = $request->validate([
            'notify_email' => ['required', 'string', Rule::in(array_keys(Notices::EMAIL))],
            'notify' => ['array'],
            'notify.*' => ['string', Rule::in($types)],
        ] + $schedule, [
            'weekly_day.*' => 'Choose a day.',
            'weekly_hour.*' => 'Choose an hour.',
            'timezone.required' => 'Choose a time zone.',
            'notify_email.*' => 'Choose how you want to be told.',
            'notify.*' => 'Choose from the list.',
        ]);
        $wanted = array_values(array_intersect($types, (array) ($data['notify'] ?? [])));
        // Kinds that cannot reach this person keep what they were (they show again if the person's role changes).
        $off = array_values(array_unique(array_merge(array_diff(Notices::off($user), $types), array_diff($types, $wanted))));
        sort($off);

        $before = $this->settings($user);
        $user->forceFill(['notify_email' => $data['notify_email'], 'notify_off' => $off === [] ? null : $off]
            + ($schedule ? ['weekly_day' => (int) $data['weekly_day'], 'weekly_hour' => (int) $data['weekly_hour'], 'timezone' => $data['timezone']] : []));
        $after = $this->settings($user);
        if ($before === $after) {
            return redirect()->to(route('profile').'#notifications')->with('notify_status', 'Nothing changed.');
        }
        $user->save();
        $changed = array_keys(array_diff_assoc($after, $before));
        ActivityEntry::record('account.notifications_changed', subject: $user,
            before: array_intersect_key($before, array_flip($changed)), after: array_intersect_key($after, array_flip($changed)));
        if ($before['email'] !== $after['email']) {
            Notices::emailChanged($user);
        }

        return redirect()->to(route('profile').'#notifications')->with('notify_status', 'Saved. You are told '.Notices::whenLabel($user).'.');
    }

    public function stopPage(Request $request, User $user): View
    {
        return view('notices.stop', ['user' => $user, 'stopped' => Notices::email($user) === 'bell', 'done' => false]);
    }

    /** The button on the page, or a mail app's one-click unsubscribe (no session, no CSRF token: the signature is the proof). */
    public function stop(Request $request, User $user): View|Response
    {
        if (Notices::email($user) !== 'bell') {
            $before = Notices::EMAIL[Notices::email($user)];
            $user->forceFill(['notify_email' => 'bell'])->save();
            ActivityEntry::record('account.notifications_changed', subject: $user, before: ['email' => $before],
                after: ['email' => Notices::EMAIL['bell'], 'from' => 'the link in the email'], actor: $user);
            Notices::emailChanged($user);
        }

        return $request->input('List-Unsubscribe') === 'One-Click'
            ? response('', 204)
            : view('notices.stop', ['user' => $user, 'stopped' => true, 'done' => true]);
    }

    /** @return array<string, string> the choice as the log shows it */
    private function settings(User $user): array
    {
        $off = Notices::off($user);

        return [
            'email' => Notices::EMAIL[Notices::email($user)],
            'switched_off' => $off === [] ? 'none' : implode(', ', array_map(fn ($t) => Notices::TYPES[$t][0], $off)),
        ] + ($user->is_super_admin ? [
            'day' => WeeklyEmails::DAYS[(int) $user->weekly_day] ?? (string) $user->weekly_day,
            'hour' => sprintf('%02d:00', (int) $user->weekly_hour),
            'timezone' => WeeklyEmails::timezone($user),
        ] : []);
    }
}
