<?php

namespace App\Work;

use App\Jobs\SendDigest;
use App\Knowledge\WeeklyEmails;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\NoticeDigest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The daily and weekly notification run of each person (docs/WORK.md
 * "Part 2"), at the day and hour of their weekly email, in their time zone:
 *
 * 1. On their weekly day, the CEO gets the weekly summary of each company
 *    they lead, the Super Admin one for the platform (a notice each).
 * 2. The board news: one notice per company when tasks they may claim
 *    arrived for their department or on the board since the last one.
 * 3. Daily and weekly digests: every notice that waits for an email, in one
 *    email. Right away: those notices went by themselves. No email: none.
 *
 * Daily (and right away, and bell only): every day from the hour. Weekly: on
 * the day, from the hour. A missed hour is caught up the same local day only;
 * a run still queued LATE_HOURS later is dropped (the notices wait for the
 * next one). One row per person and period, so nothing runs twice.
 */
final class Digests
{
    public const LATE_HOURS = 12;

    public const TRIES = 3;

    /** The period a run belongs to: the local date, or the ISO week for weekly digests. */
    public static function period(User $user, CarbonInterface $local): string
    {
        return Notices::email($user) === 'weekly' ? WeeklyEmails::week($local) : $local->format('Y-m-d');
    }

    public static function due(User $user, CarbonInterface $local): bool
    {
        if ($local->hour < (int) $user->weekly_hour) {
            return false;
        }

        return Notices::email($user) !== 'weekly' || $local->isoWeekday() === (int) $user->weekly_day;
    }

    /** Queue the runs due now. Returns how many were queued. */
    public static function plan(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $queued = 0;

        User::query()->where('status', 'active')
            ->where(fn ($q) => $q->where('is_super_admin', true)->orWhereHas('memberships', fn ($m) => $m->where('status', 'active')))
            ->chunkById(200, function (Collection $users) use ($now, &$queued) {
                $done = NoticeDigest::query()->whereIn('user_id', $users->pluck('id'))->where('created_at', '>=', $now->subDays(8))
                    ->get(['user_id', 'period'])->map(fn ($r) => $r->user_id.'|'.$r->period)->flip();
                foreach ($users as $user) {
                    $local = $now->setTimezone(WeeklyEmails::timezone($user));
                    if (! self::due($user, $local)) {
                        continue;
                    }
                    $period = self::period($user, $local);
                    if ($done->has($user->id.'|'.$period)) {
                        continue;
                    }
                    $stamp = $now->toDateTimeString();
                    $made = NoticeDigest::query()->insertOrIgnore([
                        'user_id' => $user->id, 'period' => $period, 'status' => 'queued', 'created_at' => $stamp, 'updated_at' => $stamp,
                    ]);
                    if ($made) {
                        SendDigest::dispatch((int) NoticeDigest::query()->where('user_id', $user->id)->where('period', $period)->value('id'));
                        $queued++;
                    }
                }
            });

        return $queued;
    }

    /** One person's run. Throws when the mail server fails, so the job tries again. */
    public static function run(int $id): void
    {
        $row = NoticeDigest::query()->with('user')->find($id);
        if (! $row || $row->status !== 'queued') {
            return;
        }
        if ($row->created_at->lt(now()->subHours(self::LATE_HOURS))) {
            $row->forceFill(['status' => 'late'])->save();

            return;
        }
        $user = $row->user;
        if (! $user || ! $user->isActive()) {
            $row->forceFill(['status' => 'nothing'])->save();

            return;
        }
        $row->forceFill(['attempts' => $row->attempts + 1])->save();

        // The notices are written once (unique keys), so a second try writes nothing again.
        $local = now()->setTimezone(WeeklyEmails::timezone($user));
        if ($local->isoWeekday() === (int) $user->weekly_day) {
            self::summaries($user, $local);
        }
        self::news($user, $row->period, $local);

        $sent = in_array(Notices::email($user), ['daily', 'weekly'], true)
            ? Notices::mail($user, Notices::email($user))
            : 0;
        $row->forceFill(['status' => $sent > 0 ? 'sent' : 'nothing', 'notices' => min($sent, 65535),
            'sent_at' => $sent > 0 ? now() : null, 'error' => null])->save();
    }

    public static function failed(int $id, ?Throwable $error): void
    {
        NoticeDigest::query()->whereKey($id)->where('status', 'queued')->update([
            'status' => 'failed', 'updated_at' => now(),
            'error' => mb_substr($error ? class_basename($error).': '.$error->getMessage() : 'Unknown error', 0, 255),
        ]);
    }

    /** The weekly summary of last week: each company the person leads as CEO, and the platform for the Super Admin. */
    public static function summaries(User $user, CarbonInterface $local): int
    {
        if (in_array('weekly_summary', Notices::off($user), true)) {
            return 0;
        }
        $zone = WeeklyEmails::timezone($user);
        $week = WeeklySummary::lastWeek($zone, $local);
        [$from, $to] = WeeklySummary::range($week, $zone);
        $label = WeeklySummary::label(CarbonImmutable::instance($from)->setTimezone($zone));
        $written = 0;

        $companies = Membership::query()->where('user_id', $user->id)->where('status', 'active')->where('level', 'ceo')
            ->with('tenant.subscriptions')->get()->pluck('tenant')->filter(fn ($t) => $t && $t->hasAccess());
        foreach ($companies as $company) {
            if (self::exists($user, "summary:{$company->id}:{$week}")) {
                continue;
            }
            $numbers = WeeklySummary::company($company, $from, $to);
            $written += Notices::notify([$user->id], 'weekly_summary', $company, null, "summary:{$company->id}:{$week}",
                "Weekly summary of {$company->name}, {$label}", WeeklySummary::line($numbers),
                route('activity.summary', ['week' => $week], false));
        }
        if ($user->is_super_admin && ! self::exists($user, "summary:platform:{$week}")) {
            $all = WeeklySummary::platform($from, $to);
            $sum = fn (string $key) => (int) $all['companies']->sum(fn ($c) => $c['numbers'][$key]);
            $totals = ['signIns' => $sum('signIns'), 'sessions' => $sum('sessions'), 'decided' => $sum('decided'),
                'lockouts' => $sum('lockouts') + $all['platformLockouts'], 'fast' => $sum('fast')];
            $count = $all['companies']->count();
            $written += Notices::notify([$user->id], 'weekly_summary', null, null, "summary:platform:{$week}",
                "Weekly summary of the platform, {$label}", ($count === 1 ? '1 company' : "{$count} companies").': '.WeeklySummary::line($totals),
                route('platform.activity.summary', ['week' => $week], false));
        }

        return $written;
    }

    /** One notice per company when tasks the person may claim arrived since the last one (or since the period began). */
    public static function news(User $user, string $period, CarbonInterface $local): int
    {
        if (in_array('task_news', Notices::off($user), true)) {
            return 0;
        }
        $written = 0;
        $memberships = Membership::query()->where('user_id', $user->id)->where('status', 'active')->with('tenant.subscriptions')->get()
            ->filter(fn (Membership $m) => $m->tenant && $m->tenant->hasAccess() && Tasks::canBoard($user, $m->tenant));
        foreach ($memberships as $membership) {
            $key = "news:{$membership->tenant_id}:{$period}";
            if (self::exists($user, $key)) {
                continue;
            }
            $last = Notice::query()->where('user_id', $user->id)->where('tenant_id', $membership->tenant_id)->where('type', 'task_news')->max('created_at');
            $since = $last ? CarbonImmutable::parse($last) : CarbonImmutable::instance($local)->subDays(Notices::email($user) === 'weekly' ? 7 : 1);
            $count = Tasks::board($membership)->where('owned_at', '>', $since->utc()->toDateTimeString())->count();
            if ($count === 0) {
                continue;
            }
            $written += Notices::notify([$user->id], 'task_news', $membership->tenant, null, $key,
                ($count === 1 ? '1 new task' : number_format($count).' new tasks')." you can claim in {$membership->tenant->name}",
                'For your department or on the open board, in your topics', route('board', absolute: false));
        }

        return $written;
    }

    private static function exists(User $user, string $key): bool
    {
        return Notice::query()->where('user_id', $user->id)->where('key', $key)->exists();
    }
}
