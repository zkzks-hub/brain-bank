<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Platform\CatalogSourceController;
use App\Knowledge\FactDesk;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Sources on the knowledge desk, inside the current company (S6 part 2,
 * system plan A9; docs/KNOWLEDGE.md "Knowledge desk, part 2"): the sources,
 * their stored copies and the allowed source list.
 *
 * The screens are the platform's (App\Knowledge\Screens); this controller
 * only says who may do what:
 * - see the sources and download a stored copy: the Super Admin with the
 *   company open, the company's CEOs and anyone with a knowledge switch;
 * - fetch again, allow a host, remove a host: K1, "Edit facts and sources".
 * Everyone else gets "not found".
 */
class SourceController extends Controller
{
    public function index(Request $request): View
    {
        return app(CatalogSourceController::class)->index($request, $this->desk($request));
    }

    public function show(Request $request, int $source): View
    {
        return app(CatalogSourceController::class)->show($this->desk($request), $source);
    }

    public function fetch(Request $request, int $source): RedirectResponse
    {
        return app(CatalogSourceController::class)->fetch($this->desk($request, edit: true), $source);
    }

    public function download(Request $request, int $source, int $snapshot): StreamedResponse
    {
        return app(CatalogSourceController::class)->download($this->desk($request), $source, $snapshot);
    }

    public function allow(Request $request): RedirectResponse
    {
        return app(CatalogSourceController::class)->allow($request, $this->desk($request, edit: true));
    }

    public function disallow(Request $request, int $host): RedirectResponse
    {
        return app(CatalogSourceController::class)->disallow($this->desk($request, edit: true), $host);
    }

    /** The company of the request, when this person may open the desk (and edit sources, K1); else "not found". */
    private function desk(Request $request, bool $edit = false): Tenant
    {
        $company = $this->company();
        abort_unless(FactDesk::canSee($request->user(), $company), 404);
        abort_unless(! $edit || $request->user()->holds('K1', $company), 404);

        return $company;
    }
}
