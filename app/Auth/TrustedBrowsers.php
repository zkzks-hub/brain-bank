<?php

namespace App\Auth;

use App\Http\Controllers\Account\SecurityController;
use App\Models\ActivityEntry;
use App\Models\Setting;
use App\Models\TrustedBrowser;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * "Trust this browser" (docs/TENANCY.md, Trusted browsers). After the two-step
 * code a person can trust the browser for the platform's number of days (30 by
 * default, 0 turns it off, a company can turn it off for its people). Until the
 * trust ends, that browser signs in by itself: no password, no code.
 *
 * - The cookie (httpOnly, encrypted with APP_KEY like every cookie, Secure as the
 *   session cookie, SameSite=Lax) holds "selector|key". Only the sha256 of the key
 *   is stored. Each automatic sign-in changes the key; a key that was already
 *   replaced means the cookie was copied, so the browser is forgotten at once.
 * - A session that a trusted browser signed in, or that ticked "trust", carries
 *   the row id; AccountGuard ends it as soon as the row is gone or expired, so
 *   forgetting a browser also signs it out.
 * - Trust ends on: its date, "Forget", signing out on that browser, "Sign out
 *   everywhere else" (for the other browsers), a new or reset password,
 *   two-step turned off or reset, the account disabled or its last company
 *   access disabled, the platform turning trust off, the company turning it off.
 * - A sign-in lock (App\Auth\SignIn) does not stop a trusted browser: the lock
 *   is against guessed passwords, and anyone can set it off by typing a wrong
 *   one. So locking someone out cannot sign them out of their own browser.
 */
final class TrustedBrowsers
{
    public const COOKIE = 'brain_bank_trusted';

    /** The trusted browser row behind this session, if any. */
    public const SESSION = 'auth.trusted_browser';

    public const SETTING = 'sign_in.trusted_browser_days';

    public const DEFAULT_DAYS = 30;

    public const MAX_DAYS = 90;

    /** Trusted browsers kept per account; trusting one more forgets the oldest. */
    public const MAX_PER_ACCOUNT = 10;

    /** A key just replaced still works this long, for tabs that open at the same moment. */
    public const GRACE_SECONDS = 60;

    /** The platform's number of days a browser stays trusted; 0 means nobody can trust one. */
    public static function platformDays(): int
    {
        return max(0, min(self::MAX_DAYS, (int) Setting::get(self::SETTING, self::DEFAULT_DAYS)));
    }

    /**
     * How many days $user may trust a browser for: 0 when the platform or any of
     * their companies turned it off, or when they have no two-step verification.
     */
    public static function daysFor(User $user): int
    {
        $days = self::platformDays();
        if (! $days || ! $user->isActive() || ! $user->hasTwoStep()) {
            return 0;
        }
        $blocked = $user->memberships()->where('status', 'active')
            ->whereHas('tenant', fn ($query) => $query->where('trusted_browsers', false))->exists();

        return $blocked ? 0 : $days;
    }

    /** Trust the browser of this request (just signed in with the code). */
    public static function trust(Request $request, User $user): ?TrustedBrowser
    {
        $days = self::daysFor($user);
        if (! $days) {
            return null;
        }

        // Expired rows go (everyone's: no network address is kept past its trust); past the limit, this account's oldest go.
        TrustedBrowser::query()->where('expires_at', '<=', now())->delete();
        $keep = TrustedBrowser::query()->where('user_id', $user->id)->orderByDesc('id')->limit(self::MAX_PER_ACCOUNT - 1)->pluck('id');
        TrustedBrowser::query()->where('user_id', $user->id)->whereNotIn('id', $keep)->delete();

        $key = self::newKey();
        $agent = (string) $request->userAgent();
        $browser = TrustedBrowser::create([
            'user_id' => $user->id,
            'selector' => Str::random(32),
            'token_hash' => hash('sha256', $key),
            'label' => mb_substr(SecurityController::device($agent), 0, 80),
            'user_agent' => mb_substr($agent, 0, 512) ?: null,
            'created_ip' => $request->ip(),
            'last_ip' => $request->ip(),
            'last_used_at' => now(),
            'expires_at' => now()->addDays($days),
        ]);

        self::queueCookie($browser, $key);
        $request->session()->put(self::SESSION, $browser->id);
        ActivityEntry::record('access.browser_trusted', subject: $user, after: ['device' => $browser->label, 'days' => $days]);

        return $browser;
    }

    /**
     * A guest with a trusted-browser cookie: sign them in as a new session.
     * Returns the account, or null (the cookie is then removed).
     */
    public static function signIn(Request $request): ?User
    {
        $browser = self::fromCookie($request);
        if (! $browser) {
            return null;
        }

        SignIn::complete($request, $browser->user, 'trusted browser');
        $request->session()->put(self::SESSION, $browser->id);

        return $browser->user;
    }

    /** Is the browser behind this session still trusted? Checked on every request of such a session. */
    public static function stillTrusted(User $user, int $browserId): bool
    {
        return TrustedBrowser::query()->whereKey($browserId)->where('user_id', $user->id)->live()->exists();
    }

    /** The browser row behind this request: the session's, else the cookie's (for this account). */
    public static function current(Request $request, User $user): ?TrustedBrowser
    {
        $id = $request->hasSession() ? $request->session()->get(self::SESSION) : null;
        if ($id) {
            return TrustedBrowser::query()->whereKey((int) $id)->where('user_id', $user->id)->first();
        }
        [$selector] = self::readCookie($request);

        return $selector ? TrustedBrowser::query()->where('selector', $selector)->where('user_id', $user->id)->first() : null;
    }

    /** Stop trusting one browser of $user. Its sessions end on their next request. */
    public static function forget(Request $request, User $user, TrustedBrowser $browser): void
    {
        $current = self::current($request, $user);
        $browser->delete();
        if ($current?->is($browser)) {
            self::detach($request);
        }
    }

    /** Stop trusting every browser of $user, except $keep. Returns how many. */
    public static function forgetAll(User $user, ?TrustedBrowser $keep = null): int
    {
        return TrustedBrowser::query()->where('user_id', $user->id)
            ->when($keep, fn ($query) => $query->whereKeyNot($keep->id))->delete();
    }

    /**
     * This request's session goes on as an ordinary session (its own time limit,
     * from sign-in) and the browser drops the cookie. For a session whose trust
     * was just ended on purpose, so AccountGuard does not sign it out at once.
     * $passwordChecked: the person just typed their password, so an ordinary
     * session's time limit starts again now.
     */
    public static function detach(Request $request, bool $passwordChecked = false): void
    {
        if ($request->hasSession() && $request->session()->pull(self::SESSION) !== null && $passwordChecked) {
            $request->session()->put(SignIn::SIGNED_IN_AT, now()->getTimestamp());
        }
        Cookie::queue(Cookie::forget(self::COOKIE, '/', config('session.domain')));
    }

    /** A new limit from the platform: browsers trusted for longer now end earlier; 0 forgets them all. Returns how many changed. */
    public static function applyPlatformDays(int $days): int
    {
        if ($days === 0) {
            return TrustedBrowser::query()->delete();
        }

        // Few rows (at most MAX_PER_ACCOUNT per account), so each is checked here rather than with date sums in SQL.
        $changed = 0;
        TrustedBrowser::query()->lazyById()
            ->each(function (TrustedBrowser $browser) use ($days, &$changed) {
                $end = $browser->created_at->copy()->addDays($days);
                if ($end->lt($browser->expires_at)) {
                    $end->lte(now()) ? $browser->delete() : $browser->forceFill(['expires_at' => $end])->save();
                    $changed++;
                }
            });

        return $changed;
    }

    /** A company turned trust off: its people's trusted browsers are forgotten. Returns how many. */
    public static function forgetForCompany(int $tenantId): int
    {
        return TrustedBrowser::query()->whereIn('user_id', fn ($query) => $query->select('user_id')->from('memberships')
            ->where('tenant_id', $tenantId)->where('status', 'active'))->delete();
    }

    /**
     * The cookie's browser row if it may sign in now. The key is replaced each
     * time (compare-and-swap, so two tabs at once do not trip the copy check).
     */
    private static function fromCookie(Request $request): ?TrustedBrowser
    {
        [$selector, $key] = self::readCookie($request);
        if (! $selector) {
            if ($request->cookies->has(self::COOKIE)) {
                self::detach($request);
            }

            return null;
        }

        $browser = TrustedBrowser::query()->where('selector', $selector)->with('user')->first();
        if (! $browser) {
            self::detach($request);

            return null;
        }

        $hash = hash('sha256', $key);
        $isCurrent = hash_equals($browser->token_hash, $hash);
        $isJustReplaced = ! $isCurrent && $browser->previous_hash !== null && hash_equals($browser->previous_hash, $hash)
            && $browser->rotated_at?->gt(now()->subSeconds(self::GRACE_SECONDS));

        if (! $isCurrent && ! $isJustReplaced) {
            // An old key: someone kept a copy of this cookie. Forget the browser; its sessions end too.
            $browser->delete();
            self::detach($request);
            ActivityEntry::record('access.trusted_browser_reused', subject: $browser->user,
                after: ['account' => $browser->user?->email, 'device' => $browser->label], kind: 'guest');

            return null;
        }

        if ($browser->expires_at->lte(now()) || ! $browser->user || self::daysFor($browser->user) === 0) {
            $browser->delete();
            self::detach($request);

            return null;
        }

        $seen = ['last_used_at' => now(), 'last_ip' => $request->ip()];
        if ($isCurrent) {
            $next = self::newKey();
            $swapped = TrustedBrowser::query()->whereKey($browser->id)->where('token_hash', $browser->token_hash)
                ->update($seen + ['token_hash' => hash('sha256', $next), 'previous_hash' => $browser->token_hash, 'rotated_at' => now()]);
            // Zero rows: another request changed the key a moment ago and set the new cookie; this one goes on with it.
            if ($swapped) {
                self::queueCookie($browser, $next);
            }
        } else {
            TrustedBrowser::query()->whereKey($browser->id)->update($seen);
        }

        return $browser;
    }

    /** @return array{0: ?string, 1: ?string} selector and key, or nulls when the cookie is missing or malformed */
    private static function readCookie(Request $request): array
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value) || ! preg_match('/^([A-Za-z0-9]{32})\|([A-Za-z0-9]{64})$/', $value, $match)) {
            return [null, null];
        }

        return [$match[1], $match[2]];
    }

    private static function queueCookie(TrustedBrowser $browser, string $key): void
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($browser->expires_at, true) / 60));
        Cookie::queue(Cookie::make(self::COOKIE, $browser->selector.'|'.$key, $minutes, '/',
            config('session.domain'), (bool) config('session.secure'), true, false, 'lax'));
    }

    private static function newKey(): string
    {
        return Str::random(64);
    }
}
