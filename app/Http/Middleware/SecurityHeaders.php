<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Headers on every response the application sends.
 * Pages load no scripts, no inline styles and nothing from other hosts.
 * Fonts are served from this site (public/fonts), hence font-src 'self'.
 *
 * The one exception: a conversation in Messages (docs/MESSAGES.md) loads
 * this site's own script file, which asks this site for new messages. Only
 * those two pages allow it, still without inline scripts or other hosts.
 */
class SecurityHeaders
{
    private const CSP = "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; form-action 'self'; "
        ."frame-ancestors 'none'; base-uri 'none'";

    /** Routes whose page loads public/js/messages.js. */
    public const SCRIPT_ROUTES = ['messages.room', 'messages.show'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $headers = $response->headers;
        $headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('X-Frame-Options', 'DENY');
        $headers->set('Referrer-Policy', 'same-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin');
        $headers->set('Content-Security-Policy', $request->route()?->named(...self::SCRIPT_ROUTES)
            ? self::CSP."; script-src 'self'; connect-src 'self'" : self::CSP);
        $headers->set('Cache-Control', 'no-store, private');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
