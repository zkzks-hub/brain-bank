<?php

namespace App\Http\Middleware;

use App\Tenancy\Workspace;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the company a signed-in request works in, and stops members whose
 * company has no running contract (docs/TENANCY.md). Their data is kept;
 * they see a "paused" page and can sign out or switch to another company.
 */
class ResolveWorkspace
{
    /** Routes a paused member can still use: sign out, switch, their own account security, Help, and the theme. */
    private const ALWAYS_OPEN = ['sign-out', 'workspace.switch', 'account.*', 'help', 'help.show', 'theme'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return $next($request);
        }

        $workspace = Workspace::resolve($user, $request->session()->get(Workspace::SESSION_KEY));
        $request->attributes->set(Workspace::class, $workspace);

        if ($workspace->blocked() && ! $request->routeIs(...self::ALWAYS_OPEN)) {
            return $request->is('api/*') || $request->expectsJson()
                ? response()->json(['message' => 'Access to this workspace is paused.'], 403)
                : response()->view('workspace.paused', ['workspace' => $workspace], 403);
        }

        return $next($request);
    }
}
