<?php

namespace App\Http\Middleware;

use Illuminate\Session\Middleware\StartSession as Middleware;

/**
 * The session of every page, started and saved as Laravel does it, except
 * that a request a page makes by itself reads the session and never writes
 * it (docs/MESSAGES.md, "The check of open screens").
 *
 * Laravel saves the whole session at the end of every request, and with it
 * uses up what is kept for one request only: the error of a form, what was
 * typed into it, the line that says what was saved. An open conversation asks
 * for news every few seconds. Such a check, landing between a form and the
 * page that follows it, would take those away, and one that started earlier
 * would write its older copy of the session over the newer one. So a check
 * reads who is signed in and leaves the session as it found it.
 *
 * What follows from it:
 * - a check is not use: the idle time of a session (SESSION_LIFETIME) runs on
 *   while a page only checks;
 * - nothing such a request puts into the session is kept, so it must not sign
 *   anyone in (App\Http\Middleware\TrustedBrowserSignIn leaves these routes
 *   out). Signing out works as ever: the stored session is deleted at once,
 *   not when the session is saved.
 */
class StartSession extends Middleware
{
    /** The requests a page makes by itself, by route name. */
    public const READ_ONLY_ROUTES = ['messages.news'];

    protected function saveSession($request)
    {
        if (! $request->routeIs(...self::READ_ONLY_ROUTES)) {
            parent::saveSession($request);
        }
    }
}
