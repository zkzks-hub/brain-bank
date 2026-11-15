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
 * and password reset (system plan 5.7, quality review H3):
 * - wrong passwords lock sign-in for 15 minutes, counted where they come from,
 *   so a stranger cannot lock an account's owner out:
 *   - on a browser the account signed in with before (KnownBrowsers): 5 on that browser;
 *   - anywhere else: 5 from one network, or 10 from all networks together;
 *     the second lock stops only browsers the account was never used on;
 * - 5 wrong two-step codes lock the code step of the account for 15 minutes
 *   everywhere (only someone with the password gets that far), and email the
 *   Super Admin at once;
 * - every lock is logged; 3 locks of one account in 24 hours email the Super Admin (once a day);
 * - a new password from "Forgot your password?" opens the account's locks;
 * - a session lasts 12 hours for accounts that need two-step verification and
 *   14 days for members, counted from sign-in;
 * - sessions are rows in the sessions table, so they can be listed and ended;
 * - a trusted browser signs in by itself and skips the code (TrustedBrowsers).
 */
final class SignIn
{
    /** Wrong passwords on one known browser, or from one network, that lock it. */
    public const MAX_FAILURES = 5;

    /** Wrong passwords for one email from browsers it was never used on, from any network, that lock them. */
    public const MAX_NEW_BROWSER_FAILURES = 10;

    /** Wrong two-step or recovery codes for one account, anywhere, that lock its code step. */
    public const MAX_CODE_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    /** Lockouts of one account in 24 hours that email the Super Admin. */
    public const ALERT_AFTER = 3;

    public const SIGNED_IN_AT = 'auth.signed_in_at';

    /** Who passed the password step and still owes a code: [user id, time]. */
    public const PENDING = 'two_step.pending';

    public const PENDING_SECONDS = 300;

    /** What each lock stops, for the activity log. */
    public const LOCKS = [
        'browser' => 'this browser',
        'network' => 'this network',
        'new-browsers' => 'new browsers',
        'code' => 'the code step',
    ];

    /** Where sign-ins that came through an unlisted proxy are noted, for brainbank:check. */
    public const PROXY_SEEN = 'brainbank:sign-in:forwarded';

    public static function normalise(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }

    /**
     * The network a request comes from, for counting attempts: the IPv4 address,
     * or the /64 of an IPv6 address (one connection usually holds a whole /64,
     * so single IPv6 addresses would be free to change).
     */
    public static function network(Request $request): string
    {
        $ip = (string) $request->ip();
        $binary = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? inet_pton($ip) : false;
        if ($binary === false || strlen($binary) !== 16) {
            return $ip;
        }
        if (str_starts_with($binary, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($binary, 12));
        }

        return inet_ntop(substr($binary, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * Note a sign-in that carried X-Forwarded-For from an address that is not a
     * listed proxy (config/trustedproxy.php). It may be a proxy of the host
     * that should be listed, or a visitor who set the header; brainbank:check
     * shows it so the owner can tell which.
     */
    public static function noteProxy(Request $request): void
    {
        if ($request->headers->has('X-Forwarded-For') && ! $request->isFromTrustedProxy()) {
            Cache::put(self::PROXY_SEEN, ['address' => (string) $request->server('REMOTE_ADDR'), 'at' => now()->toIso8601String()], now()->addDays(30));
        }
    }

    /** The message of a lock that stops this request signing in as $email, or null. Works the same for emails without an account. */
    public static function lockMessage(Request $request, string $email): ?string
    {
        foreach (self::places($request, $email) as $lock => $key) {
            if ($minutes = self::minutesLeft($key)) {
                return self::message($lock, $minutes);
            }
        }

        return null;
    }

    /** Count a wrong password. Returns the lock message when this one set a lock. */
    public static function failed(Request $request, string $email, ?User $account): ?string
    {
        $message = null;
        foreach (self::places($request, $email) as $lock => $key) {
            if (self::hit($key, $lock === 'new-browsers' ? self::MAX_NEW_BROWSER_FAILURES : self::MAX_FAILURES)) {
                self::lockedOut($lock, $email, $account);
                $message ??= self::message($lock, self::LOCK_MINUTES);
            }
        }

        return $message;
    }

    /** The message of the lock on the account's code step, or null. */
    public static function codeLockMessage(User $user): ?string
    {
        $minutes = self::minutesLeft(self::codeKey($user));

        return $minutes ? self::message('code', $minutes) : null;
    }

    /** Count a wrong code. Returns the lock message when this one set the lock. */
    public static function codeFailed(User $user): ?string
    {
        if (! self::hit(self::codeKey($user), self::MAX_CODE_FAILURES)) {
            return null;
        }
        self::lockedOut('code', $user->email, $user);

        return self::message('code', self::LOCK_MINUTES);
    }

    /**
     * Check a two-step or recovery code and use it up. The account row is locked
     * while doing so, so one code cannot sign in two requests at the same moment.
     * Returns the sign-in method, or null when the code is wrong.
     */
    public static function useCode(User $user, string $code): ?string
    {
        $code = trim($code);

        return $user->getConnection()->transaction(function () use ($user, $code) {
            $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            if (! $fresh || ! $fresh->hasTwoStep()) {
                return null;
            }
            if (strlen($code) <= 12 && ($step = Totp::verify($fresh->two_factor_secret, $code, $fresh->two_factor_last_step)) !== null) {
                $fresh->forceFill(['two_factor_last_step' => $step])->save();

                return 'two-step';
            }

            return RecoveryCodes::use($fresh, $code) ? 'recovery code' : null;
        });
    }

    /**
     * Open the locks of an account that proved it owns the email (new password
     * from an emailed link): new browsers and the code step. Locks on single
     * networks and browsers end on their own.
     */
    public static function unlock(string $email, ?User $account = null): void
    {
        foreach (['new-browsers' => self::newBrowsersKey($email)] + ($account ? ['code' => self::codeKey($account)] : []) as $key) {
            RateLimiter::clear($key);
            Cache::forget($key.':locked');
        }
    }

    /** Sign the person in on this request: a new session id, the sign-in time, the log entry. */
    public static function complete(Request $request, User $user, string $method = 'password'): void
    {
        $request->session()->forget([self::PENDING, TrustedBrowsers::SESSION]);
        Auth::login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SIGNED_IN_AT, now()->getTimestamp());
        // The count for this browser or network starts again, and after a right
        // code the code count too. The count for new browsers does not: others
        // may still be guessing.
        $counts = self::places($request, $user->email);
        unset($counts['new-browsers']);
        if (in_array($method, ['two-step', 'recovery code'], true)) {
            $counts[] = self::codeKey($user);
        }
        foreach ($counts as $key) {
            RateLimiter::clear($key);
        }
        KnownBrowsers::remember($request, $user->email);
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

    /** @return array<string, string> the counters that apply to this request for $email, by lock */
    private static function places(Request $request, string $email): array
    {
        $browser = KnownBrowsers::id($request, $email);

        return $browser
            ? ['browser' => 'sign-in:browser:'.sha1($browser.'|'.$email)]
            : ['network' => 'sign-in:network:'.sha1(self::network($request).'|'.$email), 'new-browsers' => self::newBrowsersKey($email)];
    }

    private static function newBrowsersKey(string $email): string
    {
        return 'sign-in:new-browsers:'.sha1($email);
    }

    private static function codeKey(User $user): string
    {
        return 'sign-in:code:'.$user->getKey();
    }

    /** Count one failure on $key; true when it reached $max and the lock was set. */
    private static function hit(string $key, int $max): bool
    {
        RateLimiter::hit($key, self::LOCK_MINUTES * 60);
        if (RateLimiter::attempts($key) < $max) {
            return false;
        }
        RateLimiter::clear($key);
        Cache::put($key.':locked', now()->getTimestamp() + self::LOCK_MINUTES * 60, self::LOCK_MINUTES * 60);

        return true;
    }

    private static function minutesLeft(string $key): int
    {
        $until = (int) Cache::get($key.':locked', 0);

        return $until > now()->getTimestamp() ? (int) ceil(($until - now()->getTimestamp()) / 60) : 0;
    }

    private static function message(string $lock, int $minutes): string
    {
        $for = $minutes === 1 ? '1 more minute' : "{$minutes} more minutes";

        return match ($lock) {
            'browser' => "Too many failed attempts. Sign-in for this account is locked on this browser for {$for}.",
            'network' => "Too many failed attempts. Sign-in for this account is locked on this network for {$for}.",
            'new-browsers' => "Too many failed attempts on this account. Sign-in from browsers it was not used on before is locked for {$for}. "
                .'A browser you signed in with before still works, or set a new password with Forgot your password? to get in now.',
            'code' => "Too many wrong codes. Sign-in for this account is locked for {$for}. "
                .'If you did not type them, someone knows your password: set a new one with Forgot your password?',
        };
    }

    private static function lockedOut(string $lock, string $email, ?User $account): void
    {
        ActivityEntry::record('access.locked_out', subject: $account,
            after: ($account ? ['account' => $account->email] : []) + ['lock' => self::LOCKS[$lock]],
            actor: null, kind: 'guest');

        if ($account) {
            $lock === 'code' ? self::alert($account, 'codes') : self::alertOnRepeat($account);
        }
    }

    private static function alertOnRepeat(User $account): void
    {
        $lockouts = ActivityEntry::query()
            ->whereNull('tenant_id')
            ->where('subject_type', 'account')->where('subject_id', $account->id)
            ->where('action', 'access.locked_out')
            ->where('created_at', '>=', now()->subDay())
            ->count();

        if ($lockouts >= self::ALERT_AFTER) {
            self::alert($account, 'repeated', $lockouts);
        }
    }

    /** Email the Super Admins, at most once a day per account and reason. */
    private static function alert(User $account, string $reason, int $lockouts = 1): void
    {
        if (! Cache::add('sign-in:alert:'.$reason.':'.$account->id, true, 86400)) {
            return;
        }

        User::query()->where('is_super_admin', true)->where('status', 'active')->each(
            fn (User $admin) => Mail::to($admin->email)->queue(new LockoutAlert($account->name, $account->email, $lockouts, $reason)),
        );
    }
}
