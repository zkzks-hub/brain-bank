<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Headers on every response the application sends.
 * Pages load no inline styles and nothing from other hosts.
 * Fonts are served from this site (public/fonts), hence font-src 'self'.
 * Scripts: only a few files of this site that add to a page which works
 * without them (docs/DESIGN.md), each loaded with this response's nonce
 * (<x-script>); no inline script, no eval. connect-src 'self' lets them ask
 * this site, and only this site, for news.
 */
class SecurityHeaders
{
    /** The request attribute that holds the response's script nonce. */
    public const NONCE = 'csp_nonce';

    private const CSP = "default-src 'none'; style-src 'self'; font-src 'self'; img-src 'self'; form-action 'self'; "
        ."frame-ancestors 'none'; base-uri 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = base64_encode(random_bytes(18));
        $request->attributes->set(self::NONCE, $nonce);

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
        $headers->set('Content-Security-Policy', self::CSP."; script-src 'nonce-{$nonce}'; connect-src 'self'");
        $headers->set('Cache-Control', 'no-store, private');

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
