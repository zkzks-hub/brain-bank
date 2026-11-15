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
 */
class TrustedBrowserSignIn
{
    private const SKIP_ROUTES = ['invitation.*', 'password.reset'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() && $request->cookies->has(TrustedBrowsers::COOKIE)
            && ! $request->routeIs(...self::SKIP_ROUTES) && ! $request->user()) {
            TrustedBrowsers::signIn($request);
        }

        return $next($request);
    }
}
