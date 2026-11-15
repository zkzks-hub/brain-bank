<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Throwable;

/**
 * Light, dark, or the device setting ("system", the default).
 *
 * Signed in, the choice is kept on the account, so it follows the person to
 * every browser. Signed out (sign-in screens, guest Help), it is kept in a
 * cookie of this browser. Choosing while signed in sets both, so the sign-in
 * screen after signing out looks the same.
 *
 * The page is rendered with data-theme="light|dark" on <html> (tokens.css),
 * or without it for "system": no script, so nothing flashes before paint.
 * The cookie is not encrypted (bootstrap/app.php) so the "updating" page,
 * which runs before the session, can read it; only the three known values
 * are ever used.
 */
class Theme
{
    public const CHOICES = ['light' => 'Light', 'dark' => 'Dark', 'system' => 'System'];

    public const COOKIE = 'bb_theme';

    /** Kept for a year; each choice renews it. */
    public const COOKIE_MINUTES = 60 * 24 * 365;

    /** The choice for this request: the account's, else this browser's, else "system". */
    public static function current(?Request $request = null): string
    {
        $request ??= request();
        $chosen = $request->user()?->theme;

        return self::valid($chosen) ? $chosen : self::fromCookie($request);
    }

    /** This browser's choice, from its cookie. */
    public static function fromCookie(Request $request): string
    {
        $value = $request->cookies->get(self::COOKIE);

        return self::valid($value) ? $value : 'system';
    }

    /**
     * The choice for a page, and the browser's cookie kept in step with the
     * account (a person who chose on another device signs out to the same theme).
     */
    public static function forPage(?Request $request = null): string
    {
        $request ??= request();
        try {
            $theme = self::current($request);
            if (self::valid($request->user()?->theme) && self::fromCookie($request) !== $theme) {
                self::remember($theme);
            }

            return $theme;
        } catch (Throwable) {
            // An error page while the database or the session is down: this browser's choice.
            return self::fromCookie($request);
        }
    }

    /** Queue this browser's cookie. */
    public static function remember(string $theme): void
    {
        Cookie::queue(Cookie::make(self::COOKIE, $theme, self::COOKIE_MINUTES));
    }

    public static function valid(mixed $value): bool
    {
        return is_string($value) && array_key_exists($value, self::CHOICES);
    }
}
