<?php

namespace App\Auth;

use App\Mail\LockoutAlert;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Sign-in rules shared by the password step, the two-step code, invitations
 * and password reset (system plan 5.7):
 * - five failed attempts on an email lock it for 15 minutes (logged; repeated
 *   lockouts email the Super Admin);
 * - a session lasts 12 hours for accounts that need two-step verification and
 *   14 days for members, counted from sign-in;
 * - sessions are rows in the sessions table, so they can be listed and ended;
 * - a trusted browser signs in by itself and skips the code (TrustedBrowsers).
 */
final class SignIn
{
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    /** Lockouts of one account in 24 hours that email the Super Admin. */
    public const ALERT_AFTER = 3;

    public const SIGNED_IN_AT = 'auth.signed_in_at';

    /** Who passed the password step and still owes a code: [user id, time]. */
    public const PENDING = 'two_step.pending';

    public const PENDING_SECONDS = 300;

    public static function normalise(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /** Minutes left on a lock for this email, 0 when it is open. Works the same for emails without an account. */
    public static function lockedFor(string $email): int
    {
        $until = (int) Cache::get(self::lockKey($email), 0);

        return $until > now()->getTimestamp() ? (int) ceil(($until - now()->getTimestamp()) / 60) : 0;
    }

    /** Count a failed attempt (password or code). The fifth locks the email; true when this one did. */
    public static function failed(string $email, ?User $account): bool
    {
        $key = self::failuresKey($email);
        RateLimiter::hit($key, self::LOCK_MINUTES * 60);
        if (RateLimiter::attempts($key) < self::MAX_FAILURES) {
            return false;
        }

        RateLimiter::clear($key);
        Cache::put(self::lockKey($email), now()->getTimestamp() + self::LOCK_MINUTES * 60, self::LOCK_MINUTES * 60);
        ActivityEntry::record('access.locked_out', subject: $account, after: $account ? ['account' => $account->email] : [],
            actor: null, kind: 'guest');

        if ($account) {
            self::alertOnRepeat($account);
        }

        return true;
    }

    public static function unlock(string $email): void
    {
        RateLimiter::clear(self::failuresKey($email));
        Cache::forget(self::lockKey($email));
    }

    /** Sign the person in on this request: a new session id, the sign-in time, the log entry. */
    public static function complete(Request $request, User $user, string $method = 'password'): void
    {
        $request->session()->forget([self::PENDING, TrustedBrowsers::SESSION]);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SIGNED_IN_AT, now()->getTimestamp());
        self::unlock($user->email);
        $user->forceFill(['last_sign_in_at' => now()])->save();
        ActivityEntry::record('access.signed_in', after: $method === 'password' ? [] : ['method' => $method]);
    }

    /** How long a session may last from sign-in. */
    public static function maxSeconds(User $user): int
    {
        return $user->requiresTwoStep() ? 12 * 3600 : 14 * 86400;
    }

    /** End every session of an account, except $keep (the current one). Returns how many ended. */
    public static function endSessions(User $user, ?string $keep = null): int
    {
        $query = self::sessions()->where('user_id', $user->id);
        if ($keep !== null) {
            $query->where('id', '!=', $keep);
        }

        return $query->delete();
    }

    /** @return \Illuminate\Database\Query\Builder the session rows (database session store) */
    public static function sessions()
    {
        return DB::connection(config('session.connection'))->table(config('session.table', 'sessions'));
    }

    private static function alertOnRepeat(User $account): void
    {
        $lockouts = ActivityEntry::query()
            ->whereNull('tenant_id')
            ->where('subject_type', 'account')->where('subject_id', $account->id)
            ->where('action', 'access.locked_out')
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($lockouts < self::ALERT_AFTER) {
            return;
        }

        User::query()->where('is_super_admin', true)->where('status', 'active')->each(
            fn (User $admin) => Mail::to($admin->email)->queue(new LockoutAlert($account->name, $account->email, $lockouts)),
        );
    }

    private static function lockKey(string $email): string
    {
        return 'sign-in-lock:'.sha1($email);
    }

    private static function failuresKey(string $email): string
    {
        return 'sign-in-failures:'.sha1($email);
    }
}
