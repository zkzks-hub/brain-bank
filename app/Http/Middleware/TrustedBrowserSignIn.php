<?php

namespace App\Http\Middleware;

use App\Auth\TrustedBrowsers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A guest whose browser is trusted (App\Auth\TrustedBrowsers) is signed in
 * here, before AccountGuard. Only on page loads (GET/HEAD): a form is never
 * sent on the strength of an automatic sign-in. Invitation and password links
 * open as they are, so another person can use them on this browser.
 *
 * A request a page makes by itself (StartSession::READ_ONLY_ROUTES) signs
 * nobody in either. Its session is never saved, so the sign-in would not
 * last, and the key of the browser would change at every such request. It is
 * answered as a guest, and the page says that the sign-in ended; loading the
 * page again signs in.
 */
class TrustedBrowserSignIn
{
    private const SKIP_ROUTES = ['invitation.*', 'password.reset', ...StartSession::READ_ONLY_ROUTES];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() && $request->cookies->has(TrustedBrowsers::COOKIE)
            && ! $request->routeIs(...self::SKIP_ROUTES) && ! $request->user()) {
            TrustedBrowsers::signIn($request);
        }

        return $next($request);
    }
}
