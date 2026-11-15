<?php

namespace App\Http\Middleware;

use App\Support\Deploy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Between a deploy and its migrations, everyone gets a short "updating" answer
 * instead of new code running on old tables (quality review M1). Runs before
 * the session, sign-in and workspace middleware, which all read tables.
 * Usually lasts under a minute: the next cron run migrates (App\Support\Deploy).
 */
class HoldDuringUpdate
{
    /** Seconds a browser or the site connector should wait before trying again. */
    public const RETRY_AFTER = 30;

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $current = Deploy::isCurrent();
        } catch (Throwable $e) {
            // The database cannot be read: not an update. The request goes on
            // and fails, or not, the way it would without this check.
            Log::warning('HoldDuringUpdate: could not compare migrations', ['exception' => $e]);
            $current = true;
        }

        if ($current) {
            return $next($request);
        }

        $headers = ['Retry-After' => (string) self::RETRY_AFTER, 'Cache-Control' => 'no-store'];
        if ($request->is('api/*') || $request->expectsJson()) {
            return response()->json(['error' => 'updating'], 503, $headers);
        }

        // "Try again" never sends a form a second time: after a POST it opens the start page.
        $again = $request->isMethod('GET') ? $request->fullUrl() : url('/');

        return response()->view('errors.updating', ['again' => $again], 503, $headers);
    }
}
