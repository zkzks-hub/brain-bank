<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Browsers an account has signed in with before (a "device cookie", OWASP
 * Authentication Cheat Sheet). It lets nobody in by itself: it only decides
 * where failed attempts are counted (App\Auth\SignIn). Wrong passwords typed on
 * a known browser count against that browser alone, so strangers who keep
 * failing on the account elsewhere cannot lock its owner out of the browser
 * they always use.
 *
 * The cookie (httpOnly, encrypted and signed with APP_KEY like every cookie,
 * Secure as the session cookie, SameSite=Lax) holds a random id for the browser
 * and, for up to 5 accounts, a hash of the email and the time of the last
 * sign-in. Each successful sign-in renews it; an entry ends after a year
 * without one. Nothing is stored on the server.
 */
final class KnownBrowsers
{
    public const COOKIE = 'brain_bank_known';

    public const DAYS = 365;

    /** Accounts remembered per browser; signing in with one more drops the oldest. */
    public const MAX_ACCOUNTS = 5;

    /** This browser's id when $email signed in on it in the last year, else null. */
    public static function id(Request $request, string $email): ?string
    {
        $cookie = self::read($request);
        $at = $cookie['emails'][self::key($email)] ?? null;

        return $cookie['id'] && $at && $at > now()->subDays(self::DAYS)->getTimestamp() ? $cookie['id'] : null;
    }

    /** Remember that $email has just signed in on this browser. */
    public static function remember(Request $request, string $email): void
    {
        $cookie = self::read($request);
        $emails = $cookie['emails'];
        unset($emails[self::key($email)]);
        $emails[self::key($email)] = now()->getTimestamp();
        arsort($emails);
        $emails = array_slice($emails, 0, self::MAX_ACCOUNTS, true);

        $value = json_encode(['id' => $cookie['id'] ?: Str::random(40), 'e' => $emails]);
        Cookie::queue(Cookie::make(self::COOKIE, $value, self::DAYS * 24 * 60, '/',
            config('session.domain'), (bool) config('session.secure'), true, false, 'lax'));
    }

    /** @return array{id: ?string, emails: array<string, int>} an empty cookie when missing or malformed */
    private static function read(Request $request): array
    {
        $data = json_decode((string) $request->cookie(self::COOKIE), true);
        $id = is_array($data) && is_string($data['id'] ?? null) && preg_match('/^[A-Za-z0-9]{40}$/', $data['id']) ? $data['id'] : null;
        $emails = [];
        if ($id && is_array($data['e'] ?? null)) {
            foreach ($data['e'] as $key => $at) {
                if (is_string($key) && preg_match('/^[0-9a-f]{40}$/', $key) && is_int($at)) {
                    $emails[$key] = $at;
                }
            }
        }

        return ['id' => $id, 'emails' => $emails];
    }

    private static function key(string $email): string
    {
        return sha1(SignIn::normalise($email));
    }
}
