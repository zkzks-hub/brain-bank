<?php

namespace App\Http\Middleware;

use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Account rules on every signed-in request (system plan 5.7):
 * - a disabled account is signed out at once;
 * - a session ends 12 hours (two-step accounts) or 14 days (members) after sign-in;
 *   a session of a trusted browser lasts while the browser is trusted, and ends
 *   at once when the trust ends (App\Auth\TrustedBrowsers);
 * - the Super Admin and CEOs must turn on two-step verification before anything else.
 */
class AccountGuard
{
    /** Routes open while two-step verification still has to be set up. */
    private const SETUP_ROUTES = ['account.two-step', 'account.two-step.store', 'account.recovery-codes', 'sign-out'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $session = $request->session();
        $signedInAt = (int) $session->get(SignIn::SIGNED_IN_AT);
        if (! $signedInAt) {
            $session->put(SignIn::SIGNED_IN_AT, $signedInAt = now()->getTimestamp());
        }

        $browser = $session->get(TrustedBrowsers::SESSION);
        $ended = $browser !== null
            ? ! TrustedBrowsers::stillTrusted($user, (int) $browser)
            : now()->getTimestamp() - $signedInAt > SignIn::maxSeconds($user);

        if (! $user->isActive() || $ended) {
            Auth::guard('web')->logout();
            $session->invalidate();
            $session->regenerateToken();
            if ($browser !== null) {
                TrustedBrowsers::detach($request);
            }

            return $this->stop($request, 401, 'Your session has ended. Sign in again.');
        }

        if ($user->requiresTwoStep() && ! $user->hasTwoStep() && ! $request->routeIs(...self::SETUP_ROUTES)) {
            return $this->stop($request, 403, 'Turn on two-step verification to continue.', route('account.two-step'));
        }

        return $next($request);
    }

    private function stop(Request $request, int $status, string $message, string $to = '/'): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return $to === '/' ? redirect('/')->withErrors(['email' => $message]) : redirect($to);
    }
}
