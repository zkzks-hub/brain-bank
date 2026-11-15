<?php

namespace App\Knowledge;

use App\Jobs\SendWeeklyEmail;
use App\Mail\WeeklyReminder;
use App\Models\Membership;
use App\Models\User;
use App\Models\WeeklyEmail;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * The weekly email of the review app (S7, system plan 5.7 and S7;
 * docs/KNOWLEDGE.md "Review app, part 4"): once a week, on the day and from
 * the hour each person chose in their own time zone, the people who review
 * cards (R1) get one email per company where cards wait for them: how many,
 * about how long, the families with the most, and a sign-in link.
 *
 * - Nothing waits: no email (the week is noted, so it is not tried again).
 * - The link signs in once and works LINK_HOURS hours. A newer weekly email of
 *   the same company, a new password or a disabled account end it. Accounts
 *   that must use two-step verification (Super Admin, CEO, platform team) get
 *   no link: their email points to Review, behind the usual sign-in. A member
 *   who turned two-step on gets the link, and is still asked for the code.
 * - The Super Admin gets none: they review on the company's behalf.
 * - Every email can be turned off from a link in it, without signing in
 *   (and by mail apps' one-click unsubscribe), or on My profile.
 * - A missed hour is caught up later the same local day, never on another day;
 *   an email the queue could not send within LATE_HOURS is dropped.
 */
final class WeeklyEmails
{
    public const LINK_HOURS = 72;

    public const DAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    public const DEFAULT_DAY = 1;

    public const DEFAULT_HOUR = 8;

    /** Sending tries before the email is marked as not sent. */
    public const TRIES = 3;

    /** An email still waiting this long after its time is not sent: it would arrive on another day. */
    public const LATE_HOURS = 12;

    /** Families named in the email. */
    public const FAMILIES = 3;

    /** The person's time zone: their own choice, else the platform's (config brainbank.timezone), else UTC. */
    public static function timezone(User $user): string
    {
        foreach ([$user->timezone, config('brainbank.timezone')] as $zone) {
            if (is_string($zone) && self::validZone($zone)) {
                return $zone;
            }
        }

        return 'UTC';
    }

    public static function validZone(string $zone): bool
    {
        return in_array($zone, DateTimeZone::listIdentifiers(), true);
    }

    /**
     * The time zones to choose from, by region, for a select.
     *
     * @return array<string, list<string>>
     */
    public static function zones(): array
    {
        $groups = [];
        foreach (DateTimeZone::listIdentifiers() as $zone) {
            $groups[str_contains($zone, '/') ? strstr($zone, '/', true) : 'Other'][] = $zone;
        }

        return $groups;
    }

    /** A time zone as people read it: "America/Toronto" becomes "Toronto (America)". */
    public static function zoneLabel(string $zone): string
    {
        if (! str_contains($zone, '/')) {
            return $zone;
        }
        $parts = explode('/', $zone);
        $region = array_shift($parts);

        return str_replace('_', ' ', implode(', ', array_reverse($parts))).' ('.$region.')';
    }

    /** The week a local time belongs to, as the ISO year and week: "2026-W47". */
    public static function week(CarbonInterface $local): string
    {
        return $local->isoFormat('GGGG-[W]WW');
    }

    /** When the person's next weekly email is due, in their time zone. */
    public static function next(User $user, ?CarbonInterface $now = null): CarbonImmutable
    {
        $local = CarbonImmutable::instance($now ?? now())->setTimezone(self::timezone($user));
        $day = (int) ($user->weekly_day ?? self::DEFAULT_DAY);
        $at = $local->startOfDay()->addDays(($day - $local->isoWeekday() + 7) % 7)->setTime((int) ($user->weekly_hour ?? self::DEFAULT_HOUR), 0);

        return $at->lessThanOrEqualTo($local) ? $at->addWeek() : $at;
    }

    /**
     * The person's memberships a weekly email can come from: active, with R1,
     * in a company whose contract covers today.
     *
     * @return Collection<int, Membership>
     */
    public static function memberships(User $user): Collection
    {
        if ($user->is_super_admin || ! $user->isActive()) {
            return collect();
        }

        return $user->memberships()->where('status', 'active')->with('tenant.subscriptions')->orderBy('tenant_id')->get()
            ->filter(fn (Membership $m) => $m->allows('R1') && $m->tenant && $m->tenant->hasAccess())->values();
    }

    /**
     * Note the weekly emails due now and queue them: one row per person,
     * company and week, so a second run sends nothing twice. Returns how many
     * were queued.
     */
    public static function plan(?CarbonInterface $now = null): int
    {
        $now = CarbonImmutable::instance($now ?? now());
        $queued = 0;

        User::query()->where('status', 'active')->where('is_super_admin', false)->where('weekly_email', true)
            ->whereHas('memberships', fn ($q) => $q->where('status', 'active'))
            ->chunkById(200, function (Collection $users) use ($now, &$queued) {
                foreach ($users as $user) {
                    $local = $now->setTimezone(self::timezone($user));
                    if ($local->isoWeekday() !== (int) $user->weekly_day || $local->hour < (int) $user->weekly_hour) {
                        continue;
                    }
                    $week = self::week($local);
                    $done = WeeklyEmail::query()->where('user_id', $user->id)->where('week', $week)->pluck('tenant_id')->map(fn ($id) => (int) $id)->all();
                    foreach (self::memberships($user) as $membership) {
                        if (in_array((int) $membership->tenant_id, $done, true)) {
                            continue;
                        }
                        $stamp = $now->toDateTimeString();
                        $made = WeeklyEmail::query()->insertOrIgnore([
                            'tenant_id' => $membership->tenant_id, 'user_id' => $user->id, 'week' => $week, 'status' => 'queued',
                            'created_at' => $stamp, 'updated_at' => $stamp,
                        ]);
                        if ($made) {
                            $id = WeeklyEmail::query()->where('tenant_id', $membership->tenant_id)->where('user_id', $user->id)->where('week', $week)->value('id');
                            SendWeeklyEmail::dispatch((int) $id);
                            $queued++;
                        }
                    }
                }
            });

        return $queued;
    }

    /**
     * Send one weekly email, with the numbers as they are now. Throws when the
     * mail server fails, so the job tries again.
     */
    public static function send(int $id): void
    {
        $row = WeeklyEmail::query()->with(['user', 'tenant.subscriptions'])->find($id);
        if (! $row || $row->status !== 'queued') {
            return;
        }
        if ($row->created_at->lt(now()->subHours(self::LATE_HOURS))) {
            $row->forceFill(['status' => 'late'])->save();

            return;
        }
        $user = $row->user;
        $company = $row->tenant;
        $membership = $user?->membershipIn($company);
        if (! $user || ! $user->isActive() || $user->is_super_admin || ! $user->weekly_email
            || ! $membership?->allows('R1') || ! $company->hasAccess()) {
            $row->forceFill(['status' => 'stopped'])->save();

            return;
        }

        $waiting = Review::suggestions($user, $company);
        if ($waiting['total'] === 0) {
            $row->forceFill(['status' => 'nothing', 'cards' => 0, 'minutes' => 0])->save();

            return;
        }

        $link = null;
        if (! $user->requiresTwoStep()) {
            $token = Str::random(48);
            // One link per person and company: the newest. Older ones stop working.
            WeeklyEmail::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKeyNot($row->id)
                ->whereNotNull('token_hash')->update(['token_hash' => null]);
            $row->forceFill(['token_hash' => hash('sha256', $token), 'link_expires_at' => now()->addHours(self::LINK_HOURS)]);
            $link = route('weekly-link.show', $token);
        }
        $row->forceFill(['cards' => min($waiting['total'], 4294967295), 'minutes' => min($waiting['minutes'], 65535), 'attempts' => $row->attempts + 1])->save();

        $next = self::next($user);
        Mail::to($user->email)->send(new WeeklyReminder(
            name: $user->name,
            company: $company->name,
            cards: $waiting['total'],
            minutes: $waiting['minutes'],
            families: $waiting['families']->take(self::FAMILIES)->map(fn (array $f) => [
                'name' => $f['family']->name, 'cards' => $f['cards'], 'conflicts' => $f['conflicts'],
            ])->all(),
            link: $link,
            twoStep: $user->hasTwoStep(),
            reviewUrl: route('review'),
            when: 'on '.self::DAYS[$next->isoWeekday()].'s from '.$next->format('H:i').' (time zone '.self::timezone($user).')',
            profileUrl: route('profile').'#weekly',
            stopUrl: self::stopUrl($user),
        ));

        $row->forceFill(['status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
    }

    /** A weekly email that could not be sent: noted, and its link ended. */
    public static function failed(int $id, ?\Throwable $error): void
    {
        WeeklyEmail::query()->whereKey($id)->where('status', 'queued')->update([
            'status' => 'failed', 'token_hash' => null, 'updated_at' => now(),
            'error' => mb_substr($error ? class_basename($error).': '.$error->getMessage() : 'Unknown error', 0, 255),
        ]);
    }

    public static function findByToken(string $token): ?WeeklyEmail
    {
        return strlen($token) === 48 && ctype_alnum($token)
            ? WeeklyEmail::query()->where('token_hash', hash('sha256', $token))->first()
            : null;
    }

    /** End every sign-in link of the person (disabled account, new password). */
    public static function endLinks(User $user): void
    {
        WeeklyEmail::query()->where('user_id', $user->id)->whereNotNull('token_hash')->update(['token_hash' => null, 'updated_at' => now()]);
    }

    /** The address that turns the person's weekly email off, signed, without signing in. */
    public static function stopUrl(User $user): string
    {
        return url(URL::signedRoute('weekly-email.stop', ['user' => $user->id], absolute: false));
    }

    /** The person's latest weekly email of a company, for My profile. */
    public static function latest(User $user, int $tenantId): ?WeeklyEmail
    {
        return WeeklyEmail::query()->where('tenant_id', $tenantId)->where('user_id', $user->id)->latest('id')->first();
    }
}
