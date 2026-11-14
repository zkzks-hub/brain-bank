<?php

namespace App\Http\Controllers;

use App\Models\ActivityEntry;
use App\Models\Tenant;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Switch the company you work in. Members choose among their active
 * memberships. The Super Admin can open any company, which is written to that
 * company's activity log, and go back to the platform.
 */
class WorkspaceController extends Controller
{
    public function switch(Request $request): RedirectResponse
    {
        $user = $request->user();
        $wanted = $request->input('company');

        if ($user->is_super_admin && $wanted === 'platform') {
            $request->session()->forget(Workspace::SESSION_KEY);

            return redirect()->route('platform.companies');
        }

        abort_unless(is_numeric($wanted), 404);

        if ($user->is_super_admin) {
            $company = Tenant::findOrFail((int) $wanted);
            if ((int) $request->session()->get(Workspace::SESSION_KEY) !== $company->id) {
                ActivityEntry::record('workspace.opened', $company, $company);
            }
        } else {
            $company = $user->memberships()->where('status', 'active')->where('tenant_id', (int) $wanted)->first()?->tenant;
            abort_unless($company, 404);
        }

        $request->session()->put(Workspace::SESSION_KEY, $company->id);

        // An address inside the app to land on, for example a person's page from the platform.
        $next = (string) $request->input('next');

        return redirect(preg_match('#^/[a-z][a-z0-9/_-]*$#', $next) ? $next : '/');
    }
}
