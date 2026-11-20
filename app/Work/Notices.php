<?php

namespace App\Work;

use App\Chat\Messages;
use App\Jobs\SendNotices;
use App\Knowledge\WeeklyEmails;
use App\Mail\NoticesMail;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\AiChatMessage;
use App\Models\AskedQuestion;
use App\Models\Card;
use App\Models\Comment;
use App\Models\Gap;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\Pilot;
use App\Models\PublishBatch;
use App\Models\PublishPolicy;
use App\Models\SiteBatch;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Pilot\Decisions;
use App\Pilot\Feedback;
use App\Publishing\Batches;
use App\Publishing\SiteSync;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Throwable;

/**
 * Notifications (S8 part 2, system plan 13.5; docs/WORK.md "Part 2"): the
 * bell with its unread count, and email right away, in a daily digest (the
 * default) or a weekly digest, or not at all.
 *
 * - Written from the activity log entry of the event (fromEntry, called when
 *   the entry is created), in the same transaction: the log and the bell can
 *   never disagree, and an action that is rolled back tells nobody.
 * - Once per person and event: notices are unique per person and key.
 * - Never the person who acted. Only active accounts, with an active
 *   membership in the company of the notice (the Super Admin: any company).
 * - Each kind can be switched off (users.notify_off). Kinds that already send
 *   their own alert email (lockouts, background work) are bell only.
 * - Email: at most one a day (the weekly summary and the board news travel
 *   in the digest), except for people who chose "right away": they get one
 *   email a minute at most, with everything that waited.
 * - Notifications never carry knowledge text (statements, notes): a title,
 *   the family, and the link to the exact object, behind the sign-in.
 */
final class Notices
{
    /** How a person is told by email. */
    public const EMAIL = [
        'instant' => 'Right away',
        'daily' => 'Daily digest',
        'weekly' => 'Weekly digest',
        'bell' => 'No email, only the bell',
    ];

    public const DEFAULT_EMAIL = 'daily';

    /**
     * The kinds of notification: [what the person switches, who gets it, emailed].
     * who: member (anyone in a company), any (anyone in a company, and the Super Admin), ceo (CEOs; the Super Admin for some), super (the Super Admin),
     * signer (people with K5), publisher (people with K4 or K5, and the Super Admin),
     * room and direct (people in a room, or with private messages, in a company that uses Messages; docs/MESSAGES.md).
     * Not emailed: kinds that already have their own alert email.
     */
    public const TYPES = [
        'task_mine' => ['A task is given or forwarded to me', 'member', true],
        'task_news' => ['New tasks I can claim: for my department, or on the board in my topics', 'member', true],
        'contribution' => ['Decisions on the statements I added', 'member', true],
        'boost_answer' => ['Answers to my AI boost requests', 'member', true],
        'boost_request' => ['Someone asks for an AI boost', 'ceo', true],
        'task_alert' => ['A task is forwarded twice without an answer, past its due date, or waiting 7 days', 'ceo', true],
        'weekly_summary' => ['The weekly summary of the company', 'ceo', true],
        'lockout' => ['Sign-in lockouts', 'super', false],
        'ai_cap' => ['AI spending caps reached or close', 'super', true],
        'job_failure' => ['Background work that failed or stopped', 'super', false],
        'mention' => ['Someone mentions me in a discussion', 'member', true],
        'discussion' => ['New comments in discussions I wrote in or was mentioned in', 'any', true],
        'signoff' => ['A policy table or publish batch waits for my signature', 'signer', true],
        'publish_news' => ['Publish batches I prepared, signed or rolled back: published, failed or rolled back', 'publisher', true],
        'site_batch' => ['A change batch waits to be applied on the company\'s site', 'website', true],
        'badge' => ['I earn a badge', 'member', true],
        'asked' => ['A question I sent from Ask to the open board is answered', 'member', true],
        'pilot' => ['Pilots I take part in: when I am put in one, when its feedback opens, and its decision', 'member', true],
        'chat_mention' => ['Someone mentions me in the room', 'room', true],
        'chat_direct' => ['A private message, when I had read all the earlier ones', 'direct', true],
    ];

    /** Seconds an instant email waits, so events of the same minute travel together. */
    public const INSTANT_DELAY = 60;

    /** Lines in one email; the rest are on the bell. */
    public const MAIL_LINES = 25;

    /** A notice still waiting this long for its email is not emailed any more (it stays on the bell). */
    public const MAIL_DAYS = 14;

    /** Read notices are deleted after this many days, unread ones after KEEP_DAYS (App\Support\Cleanup). */
    public const KEEP_READ_DAYS = 90;

    public const KEEP_DAYS = 180;

    /** The unread count on the bell stops here ("99+"). */
    public const COUNT_MAX = 99;

    // ------------------------------------------------------------------ the person's choice

    public static function email(User $user): string
    {
        return array_key_exists((string) $user->notify_email, self::EMAIL) ? (string) $user->notify_email : self::DEFAULT_EMAIL;
    }

    /** @return list<string> the kinds the person switched off */
    public static function off(User $user): array
    {
        return array_values(array_intersect((array) ($user->notify_off ?? []), array_keys(self::TYPES)));
    }

    /**
     * The kinds that can reach this person, for My profile.
     *
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public static function typesFor(User $user): array
    {
        $ceo = $user->memberships()->where('status', 'active')->where('level', 'ceo')->exists();
        $member = $user->memberships()->where('status', 'active')->exists();

        $mine = $user->memberships()->where('status', 'active')->get(['tenant_id', 'level', 'permissions', 'status']);
        $signer = $mine->contains(fn ($m) => $m->allows('K5'));
        $publisher = $user->is_super_admin || $mine->contains(fn ($m) => $m->allows('K4') || $m->allows('K5'));
        $website = $mine->contains(fn ($m) => $m->allows('W2'));
        $chat = $mine->filter(fn ($m) => Messages::on((int) $m->tenant_id));

        return array_filter(self::TYPES, fn (array $type) => match ($type[1]) {
            'member' => $member,
            'signer' => $signer,
            'publisher' => $publisher,
            'website' => $website,
            'room' => $chat->contains(fn ($m) => Messages::inRoom($m)),
            'direct' => $chat->contains(fn ($m) => Messages::hasDirect($m)),
            'any' => $member || $user->is_super_admin,
            'ceo' => $ceo || $user->is_super_admin,
            'super' => $user->is_super_admin,
        });
    }

    // ------------------------------------------------------------------ the bell

    /** Unread notices, for the bell (one indexed count, capped). */
    public static function unread(User $user): int
    {
        return Notice::query()->where('user_id', $user->id)->whereNull('read_at')->limit(self::COUNT_MAX + 1)->count();
    }

    /** The address a notice opens, safe to redirect to: a path inside the app, or the bell. */
    public static function target(Notice $notice): string
    {
        $link = (string) $notice->link;

        return preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%\#]*$#', $link) ? $link : route('notices', absolute: false);
    }

    public static function markAllRead(User $user): int
    {
        return Notice::query()->where('user_id', $user->id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    // ------------------------------------------------------------------ writing, from the activity log

    /**
     * Write the notices an activity log entry stands for. Called for every new
     * entry (ActivityEntry::created). A problem here is reported and never
     * stops the work the entry records.
     */
    public static function fromEntry(ActivityEntry $entry): void
    {
        try {
            self::write($entry);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function write(ActivityEntry $entry): void
    {
        $action = (string) $entry->action;
        if (! preg_match('/^(task|knowledge|ai|access|discussion|publish|sync|rewards|pilot)\./', $action)) {
            return;
        }
        $company = $entry->tenant_id ? Tenant::query()->find($entry->tenant_id) : null;
        $key = 'activity:'.$entry->id;

        switch (true) {
            case in_array($action, ['task.forwarded', 'task.assigned'], true):
                $task = self::task($entry);
                if ($task && $task->state === 'held' && $task->owner_user_id) {
                    $who = $entry->user_id ? User::query()->whereKey($entry->user_id)->value('name') : null;
                    $kind = mb_strtolower(Task::KINDS[$task->kind] ?? 'task');
                    $title = $action === 'task.forwarded'
                        ? ($who ? "{$who} forwarded a {$kind} to you" : "A {$kind} was forwarded to you")
                        : ($who ? "{$who} gave you a {$kind}" : "A {$kind} was given to you");
                    self::notify([(int) $task->owner_user_id], 'task_mine', $company, $entry, $key, $title,
                        self::taskBody($task), route('tasks.show', $task->id, false));
                }
                break;

            case $action === 'task.done':
                // A question someone sent from Ask (docs/ASK.md) is answered: they hear it, and can ask again.
                $task = self::task($entry);
                $gap = $task && $task->kind === 'question' && $task->gap_id && $company
                    ? Gap::query()->where('tenant_id', $company->id)->find($task->gap_id) : null;
                $asked = $gap?->kind === 'asked' && $gap->asked_question_id
                    ? AskedQuestion::query()->where('tenant_id', $company->id)->find($gap->asked_question_id) : null;
                if ($asked) {
                    $chat = $asked->ai_chat_message_id
                        ? AiChatMessage::query()->where('tenant_id', $company->id)->whereKey($asked->ai_chat_message_id)->value('ai_chat_id') : null;
                    self::notify([(int) $asked->asked_by], 'asked', $company, $entry, $key, 'A question you sent to the open board is answered',
                        mb_substr($asked->question, 0, 200), $chat ? route('ask.show', $chat, false) : route('ask', absolute: false));
                }
                break;

            case in_array($action, ['task.escalated', 'task.flagged'], true):
                $task = self::task($entry);
                if ($task && $company) {
                    $kind = Task::KINDS[$task->kind] ?? 'Task';
                    $title = $action === 'task.escalated'
                        ? "{$kind} forwarded twice without an answer: now on the open board"
                        : ($task->isOverdue() ? "{$kind} past its due date" : "{$kind} waiting ".Tasks::FLAG_DAYS.' days with one owner');
                    self::notify(self::ceos($company), 'task_alert', $company, $entry, $key, $title,
                        self::taskBody($task, withOwner: true), route('tasks.show', $task->id, false));
                }
                break;

            case (bool) preg_match('/^knowledge\.added_(approved|corrected|rejected|internal)$/', $action, $m):
            case $action === 'knowledge.card_decision_undone':
                $card = $entry->subject_type === 'card' && $company
                    ? Card::query()->where('tenant_id', $company->id)->whereKey($entry->subject_id)->with('family:id,name')->first() : null;
                if ($card && $card->kind === 'added' && $card->added_by) {
                    $title = match ($m[1] ?? 'undone') {
                        'approved' => 'A statement you added was found true',
                        'corrected' => 'A statement you added was corrected',
                        'rejected' => 'A statement you added was found not true',
                        'internal' => 'A statement you added was kept for the staff only',
                        default => 'A decision on a statement you added was undone: it waits for review again',
                    };
                    self::notify([(int) $card->added_by], 'contribution', $company, $entry, $key, $title,
                        $card->family?->name ? 'Family: '.$card->family->name : null,
                        $card->addition_id ? route('review.added.show', $card->addition_id, false) : route('review.added', absolute: false));
                }
                break;

            case $action === 'ai.boost_requested':
                $boost = self::boost($entry);
                if ($boost && $company) {
                    $person = $boost->membership?->user;
                    // Only the Super Admin boosts a CEO; a CEO boosts the people they manage.
                    $to = $boost->membership?->isCeo() ? self::superAdmins() : self::ceos($company);
                    self::notify($to, 'boost_request', $company, $entry, $key,
                        ($person?->name ?? 'Someone').' asks for an AI boost', 'Effort: '.$boost->effort, route('boosts', absolute: false));
                }
                break;

            case in_array($action, ['ai.boost_granted', 'ai.boost_declined'], true):
                $boost = self::boost($entry);
                $person = $boost?->membership?->user_id;
                if ($boost && $person && $company) {
                    $title = $action === 'ai.boost_granted'
                        ? ($boost->requested_by ? 'Your AI boost request was granted' : 'You got an AI boost')
                        : 'Your AI boost request was declined';
                    self::notify([(int) $person], 'boost_answer', $company, $entry, $key, $title,
                        $boost->expires_at ? 'Until '.$boost->expires_at->format('j M Y, H:i').' UTC' : null, route('profile', absolute: false).'#my-ai');
                }
                break;

            case $action === 'discussion.commented':
                // Mentions first: a person told by name gets that notice, not also the reply one (one notice per person and key).
                $comment = $entry->subject_type === 'comment' && $company
                    ? Comment::query()->where('tenant_id', $company->id)->whereKey($entry->subject_id)->first() : null;
                $subject = $comment ? Discussions::subject($company, $comment->subject_type, (int) $comment->subject_id) : null;
                if ($comment && $subject) {
                    [$mentioned, $others] = Discussions::audience($company, $comment, $subject);
                    $who = User::query()->whereKey($comment->user_id)->value('name') ?? 'Someone';
                    $on = mb_strtolower(Discussions::label($subject));
                    $family = Discussions::families($company, $subject)->first()?->name;
                    $body = 'On '.(preg_match('/^[aeiou]/', $on) ? 'an ' : 'a ').$on.($family ? ' · Family: '.$family : '');
                    $link = route('discussions.show', [$comment->subject_type, $comment->subject_id], false).'#comment-'.$comment->id;
                    self::notify($mentioned, 'mention', $company, $entry, $key, "{$who} mentioned you in a discussion", $body, $link);
                    self::notify($others, 'discussion', $company, $entry, $key, "{$who} wrote in a discussion you take part in", $body, $link);
                }
                break;

            case $action === 'rewards.badge_earned':
                // Badges (docs/REWARDS.md "Badges"): the person who earned it. The system acts, so they are not left out as the actor.
                if ($company && $entry->subject_type === 'account' && $entry->subject_id) {
                    $badge = (string) (((array) $entry->after)['badge'] ?? 'a badge');
                    self::notify([(int) $entry->subject_id], 'badge', $company, $entry, $key, "You earned a badge: {$badge}",
                        'In '.$company->name, route('points', absolute: false).'#badges');
                }
                break;

            case in_array($action, ['pilot.planned', 'pilot.changed'], true):
                // The people of the pilot (docs/PILOT.md "Telling the people"): once each, when they are put in it.
                // Everyone in it now is told with the same key, so a person told before is not told again.
                $pilot = self::pilot($entry, $company);
                if ($pilot && $pilot->isOpen()) {
                    self::notify(Feedback::peopleIds($pilot), 'pilot', $company, $entry, 'pilot:'.$pilot->id.':in',
                        'You are in a pilot: '.($pilot->family?->name ?? 'a family'),
                        'From '.$pilot->starts_on->format('j M').' to '.$pilot->ends_on->format('j M Y').'. Review its cards as usual; at the end, three short questions.',
                        route('pilot.feedback', $pilot->id, false));
                }
                break;

            case in_array($action, ['pilot.cancelled', 'pilot.decided', 'pilot.decision_changed'], true):
                $pilot = self::pilot($entry, $company);
                if ($pilot) {
                    $title = $action === 'pilot.cancelled'
                        ? 'A pilot you were in is cancelled: '.($pilot->family?->name ?? 'a family')
                        : 'The pilot you took part in is decided: '.Decisions::label($pilot->decision);
                    self::notify(Feedback::peopleIds($pilot), 'pilot', $company, $entry, $key, $title, $pilot->title(),
                        route('pilot.feedback', $pilot->id, false));
                }
                break;

            case $action === 'publish.policy_proposed':
                $policy = $company && $entry->subject_type === 'publish_policy' ? PublishPolicy::query()->where('tenant_id', $company->id)->find($entry->subject_id) : null;
                if ($policy && $policy->status === 'draft') {
                    self::notify(Batches::signers($company), 'signoff', $company, $entry, $key,
                        "Version {$policy->version} of the policy table waits for your signature", null, route('publish.policy', absolute: false));
                }
                break;

            case $action === 'publish.batch_prepared':
                $batch = self::batch($entry, $company);
                if ($batch) {
                    self::notify(Batches::signers($company), 'signoff', $company, $entry, $key,
                        "Publish batch {$batch->number} waits for your signature", self::batchBody($batch), route('publish.batch', $batch->id, false));
                }
                break;

            case in_array($action, ['publish.batch_published', 'publish.batch_failed', 'publish.batch_rolled_back', 'publish.rollback_failed'], true):
                $batch = self::batch($entry, $company);
                if ($batch) {
                    $title = match ($action) {
                        'publish.batch_published' => "Publish batch {$batch->number} is published",
                        'publish.batch_failed' => "Publish batch {$batch->number} could not be published",
                        'publish.batch_rolled_back' => "Publish batch {$batch->number} is rolled back",
                        default => "Publish batch {$batch->number} could not be rolled back",
                    };
                    $to = array_filter([(int) $batch->prepared_by, (int) $batch->signed_by, (int) $batch->rolled_back_by]);
                    if (in_array($action, ['publish.batch_failed', 'publish.rollback_failed'], true)) {
                        $to = array_merge($to, self::superAdmins());
                    }
                    self::notify(array_values($to), 'publish_news', $company, $entry, $key, $title, self::batchBody($batch), route('publish.batch', $batch->id, false));
                }
                break;

            case $action === 'sync.batch_ready':
                // Only when a batch starts waiting: a newer one replacing it is the same news.
                $batch = $company && $entry->subject_type === 'site_batch' ? SiteBatch::query()->where('tenant_id', $company->id)->find($entry->subject_id) : null;
                if ($batch && $batch->status === 'ready' && ! isset(((array) $entry->after)['replaces'])) {
                    $body = number_format($batch->products_set).' products updated, '.number_format($batch->products_cleared).' cleared'
                        .($batch->facts_removed > 0 ? ' · Facts leave the site or change: apply it soon' : '');
                    self::notify(SiteSync::appliers($company), 'site_batch', $company, $entry, $key,
                        "Change batch {$batch->number} waits to be applied on the site", $body, route('site-sync.batch', $batch->id, false));
                }
                break;

            case $action === 'access.locked_out':
                // Only lockouts of real accounts: guessed addresses would fill the bell.
                if ($entry->subject_type === 'account' && $entry->subject_id) {
                    $after = (array) $entry->after;
                    self::notify(self::superAdmins(), 'lockout', null, $entry, $key,
                        'Sign-in locked for '.($after['account'] ?? 'an account'), isset($after['lock']) ? 'Lock: '.$after['lock'] : null,
                        route('platform.accounts.show', $entry->subject_id, false));
                }
                break;

            case in_array($action, ['ai.cap_reached', 'ai.cap_alert'], true):
                $after = (array) $entry->after;
                self::notify(self::superAdmins(), 'ai_cap', null, $entry, $key,
                    ($action === 'ai.cap_reached' ? 'AI spending cap reached: ' : 'AI spending close to its cap: ').($after['cap'] ?? 'a cap'),
                    isset($after['spent'], $after['limit']) ? $after['spent'].' of '.$after['limit'].' this month' : null,
                    route('platform.ai.caps', absolute: false));
                break;
        }
    }

    /**
     * Tell the Super Admins about background work (App\Support\Health). Bell
     * only: the health alert email goes out by itself.
     */
    public static function backgroundWork(string $title, ?string $body, string $key): void
    {
        try {
            self::notify(self::superAdmins(), 'job_failure', null, null, 'health:'.$key, $title, $body,
                route('help.show', 'running-the-server', false));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Write one notice for each of $userIds who may get it, and queue the
     * instant emails. Returns how many were written.
     *
     * @param  list<int>  $userIds
     */
    public static function notify(array $userIds, string $type, ?Tenant $company, ?ActivityEntry $entry, string $key,
        string $title, ?string $body, string $link): int
    {
        $userIds = array_values(array_unique(array_diff(array_map('intval', $userIds), [(int) ($entry?->user_id ?? 0), 0])));
        if ($userIds === []) {
            return 0;
        }
        $people = User::query()->whereIn('id', $userIds)->where('status', 'active')
            ->get(['id', 'is_super_admin', 'notify_email', 'notify_off']);
        if ($company) {
            $members = Membership::query()->where('tenant_id', $company->id)->where('status', 'active')
                ->whereIn('user_id', $people->pluck('id'))->pluck('user_id')->map(fn ($id) => (int) $id)->all();
            $people = $people->filter(fn (User $u) => $u->is_super_admin || in_array($u->id, $members, true));
        }
        $emailed = self::TYPES[$type][2];
        $rows = [];
        $instant = [];
        $now = now()->toDateTimeString();
        foreach ($people as $person) {
            if (in_array($type, self::off($person), true)) {
                continue;
            }
            $channel = self::email($person);
            $mail = $emailed && $channel !== 'bell' ? 'waiting' : 'none';
            $rows[] = [
                'user_id' => $person->id, 'tenant_id' => $company?->id, 'activity_id' => $entry?->id, 'type' => $type,
                'key' => mb_substr($key, 0, 64), 'title' => mb_substr($title, 0, 200), 'body' => $body !== null ? mb_substr($body, 0, 300) : null,
                'link' => mb_substr($link, 0, 300), 'mail' => $mail, 'created_at' => $now,
            ];
            if ($mail === 'waiting' && $channel === 'instant') {
                $instant[] = $person->id;
            }
        }
        if ($rows === []) {
            return 0;
        }
        $written = Notice::query()->insertOrIgnore($rows);
        foreach ($instant as $id) {
            SendNotices::dispatch($id)->afterCommit()->delay(now()->addSeconds(self::INSTANT_DELAY));
        }

        return $written;
    }

    // ------------------------------------------------------------------ email

    /**
     * Email a person's waiting notices in one email (right away, or as their
     * digest). Returns how many it carried. Throws when the mail server
     * fails: the notices wait again, and the job tries again.
     */
    public static function mail(User $user, string $kind): int
    {
        $batch = (string) Str::ulid();
        $old = now()->subDays(self::MAIL_DAYS);
        Notice::query()->where('user_id', $user->id)->where('mail', 'waiting')->where('created_at', '<', $old)
            ->update(['mail' => 'late']);
        $claimed = Notice::query()->where('user_id', $user->id)->where('mail', 'waiting')->whereNull('mail_batch')
            ->update(['mail_batch' => $batch]);
        if ($claimed === 0) {
            return 0;
        }
        $notices = Notice::query()->where('mail_batch', $batch)->with('tenant:id,name')->orderBy('id')->get();

        try {
            $zone = WeeklyEmails::timezone($user);
            $lines = $notices->take(self::MAIL_LINES)->map(fn (Notice $n) => [
                'title' => $n->title, 'body' => $n->body, 'company' => $n->tenant?->name,
                'at' => $n->created_at->setTimezone($zone)->format('D j M, H:i'),
                'url' => route('notices.open', $n->id),
            ])->all();
            Mail::to($user->email)->send(new NoticesMail(
                name: $user->name, kind: $kind, lines: $lines, more: max(0, $notices->count() - self::MAIL_LINES),
                bellUrl: route('notices'), settingsUrl: route('profile').'#notifications', stopUrl: self::stopUrl($user),
                when: self::whenLabel($user),
            ));
        } catch (Throwable $e) {
            Notice::query()->where('mail_batch', $batch)->update(['mail_batch' => null]);
            throw $e;
        }
        Notice::query()->where('mail_batch', $batch)->update(['mail' => 'sent', 'emailed_at' => now(), 'mail_batch' => null]);

        return $notices->count();
    }

    /** The person's email schedule in words, for the emails and My profile. */
    public static function whenLabel(User $user): string
    {
        $hour = sprintf('%02d:00', (int) ($user->weekly_hour ?? WeeklyEmails::DEFAULT_HOUR));
        $zone = WeeklyEmails::timezone($user);

        return match (self::email($user)) {
            'instant' => 'right away',
            'weekly' => 'once a week, on '.WeeklyEmails::DAYS[(int) ($user->weekly_day ?? 1)].'s from '.$hour.' ('.$zone.')',
            'bell' => 'never by email',
            default => 'once a day, from '.$hour.' ('.$zone.')',
        };
    }

    /** The address that stops notification emails (the bell stays), signed, without signing in. */
    public static function stopUrl(User $user): string
    {
        return url(URL::signedRoute('notices.stop', ['user' => $user->id], absolute: false));
    }

    /**
     * The person chose a new way to be told: notices waiting for an email go
     * by the new choice (no email: they stay on the bell; right away: now).
     */
    public static function emailChanged(User $user): void
    {
        $channel = self::email($user);
        if ($channel === 'bell') {
            Notice::query()->where('user_id', $user->id)->where('mail', 'waiting')->whereNull('mail_batch')->update(['mail' => 'none']);
        } elseif ($channel === 'instant' && Notice::query()->where('user_id', $user->id)->where('mail', 'waiting')->exists()) {
            SendNotices::dispatch($user->id)->afterCommit();
        }
    }

    /** Delete old notices: read ones after KEEP_READ_DAYS, all after KEEP_DAYS. */
    public static function prune(): int
    {
        return Notice::query()->whereNotNull('read_at')->where('created_at', '<', now()->subDays(self::KEEP_READ_DAYS))->limit(5000)->delete()
            + Notice::query()->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->limit(5000)->delete();
    }

    // ------------------------------------------------------------------ inside

    private static function pilot(ActivityEntry $entry, ?Tenant $company): ?Pilot
    {
        return $company && $entry->subject_type === 'pilot'
            ? Pilot::query()->where('tenant_id', $company->id)->with('family:id,name')->find($entry->subject_id) : null;
    }

    /** @return list<int> the company's active CEOs with active accounts */
    public static function ceos(Tenant $company): array
    {
        return Membership::query()->where('memberships.tenant_id', $company->id)->where('memberships.status', 'active')->where('level', 'ceo')
            ->join('users', 'users.id', '=', 'memberships.user_id')->where('users.status', 'active')
            ->pluck('memberships.user_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return list<int> */
    public static function superAdmins(): array
    {
        return User::query()->where('is_super_admin', true)->where('status', 'active')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private static function task(ActivityEntry $entry): ?Task
    {
        return $entry->subject_type === 'task' && $entry->tenant_id
            ? Task::query()->where('tenant_id', $entry->tenant_id)->whereKey($entry->subject_id)->with(['family:id,name', 'holder:id,name', 'department:id,name'])->first()
            : null;
    }

    private static function batch(ActivityEntry $entry, ?Tenant $company): ?PublishBatch
    {
        return $company && $entry->subject_type === 'publish_batch'
            ? PublishBatch::query()->where('tenant_id', $company->id)->find($entry->subject_id) : null;
    }

    private static function batchBody(PublishBatch $batch): string
    {
        return number_format($batch->added).' added, '.number_format($batch->changed).' changed, '.number_format($batch->removed).' removed';
    }

    private static function boost(ActivityEntry $entry): ?AiBoost
    {
        return $entry->subject_type === 'ai_boost' && $entry->tenant_id
            ? AiBoost::query()->where('tenant_id', $entry->tenant_id)->whereKey($entry->subject_id)->with('membership.user:id,name')->first()
            : null;
    }

    /** What a task notice says under its title: the family, the due date, a note to read, who has it. No knowledge text. */
    private static function taskBody(Task $task, bool $withOwner = false): ?string
    {
        $parts = array_filter([
            $task->family?->name ? 'Family: '.$task->family->name : null,
            $withOwner ? 'With: '.$task->ownerLabel() : null,
            $task->due_on ? 'Due '.$task->due_on->format('j M Y') : null,
            $task->note !== null && $task->note !== '' ? 'With a note' : null,
        ]);

        return $parts === [] ? null : implode(' · ', $parts);
    }

    /** The bell's list: newest first, 30 a page. */
    public static function forUser(User $user, bool $unreadOnly): Paginator
    {
        return Notice::query()->where('user_id', $user->id)->when($unreadOnly, fn ($q) => $q->whereNull('read_at'))
            ->with('tenant:id,name')->orderByDesc('id')->simplePaginate(30)->withQueryString();
    }
}
