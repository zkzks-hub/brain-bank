<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Platform\CardController;
use App\Http\Controllers\Platform\CatalogFamilyController;
use App\Http\Controllers\Platform\CatalogSourceController;
use App\Http\Controllers\Platform\StatementController;
use App\Knowledge\FactDesk;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Product families on the knowledge desk, inside the current company (S6
 * part 2, system plan A5 and A6; docs/KNOWLEDGE.md "Knowledge desk, part 2"):
 * the families, one family with its pipeline, products and defect report, its
 * statements and its review cards.
 *
 * The screens are the platform's (App\Knowledge\Screens keeps the links on
 * the desk); this controller only says who may do what:
 * - see: the Super Admin with the company open, the company's CEOs and anyone
 *   with a knowledge switch (FactDesk::canSee);
 * - run a step of the pipeline (check, list sources, read them, stop and
 *   resume the reading, draft, build the cards): K1, "Edit facts and sources";
 * - download the defect report: K1, or M4 "Export data".
 * Everyone else gets "not found".
 */
class FamilyController extends Controller
{
    public function index(Request $request): View
    {
        return app(CatalogFamilyController::class)->index($this->desk($request));
    }

    public function show(Request $request, int $family): View
    {
        return app(CatalogFamilyController::class)->show($request, $this->desk($request), $family);
    }

    public function check(Request $request, int $family): RedirectResponse
    {
        return app(CatalogFamilyController::class)->check($this->desk($request, 'K1'), $family);
    }

    public function csv(Request $request, int $family): StreamedResponse
    {
        return app(CatalogFamilyController::class)->csv($this->desk($request, 'K1', 'M4'), $family);
    }

    public function sources(Request $request, int $family): RedirectResponse
    {
        return app(CatalogSourceController::class)->find($this->desk($request, 'K1'), $family);
    }

    public function statements(Request $request, int $family): View
    {
        return app(StatementController::class)->index($request, $this->desk($request), $family);
    }

    public function extract(Request $request, int $family): RedirectResponse
    {
        return app(StatementController::class)->extract($request, $this->desk($request, 'K1'), $family);
    }

    public function live(Request $request, int $family): JsonResponse
    {
        return app(CatalogFamilyController::class)->live($request, $this->desk($request), $family);
    }

    public function pause(Request $request, int $family): RedirectResponse
    {
        return app(StatementController::class)->pause($request, $this->desk($request, 'K1'), $family);
    }

    public function resume(Request $request, int $family): RedirectResponse
    {
        return app(StatementController::class)->resume($request, $this->desk($request, 'K1'), $family);
    }

    public function cards(Request $request, int $family): View
    {
        return app(CardController::class)->index($request, $this->desk($request), $family);
    }

    public function draft(Request $request, int $family): RedirectResponse
    {
        return app(CardController::class)->draft($request, $this->desk($request, 'K1'), $family);
    }

    public function build(Request $request, int $family): RedirectResponse
    {
        return app(CardController::class)->build($request, $this->desk($request, 'K1'), $family);
    }

    /**
     * The company of the request, when this person may open the desk and
     * holds one of $switches (any, when none is named); else "not found".
     */
    private function desk(Request $request, string ...$switches): Tenant
    {
        $company = $this->company();
        $user = $request->user();
        abort_unless(FactDesk::canSee($user, $company), 404);
        abort_unless($switches === [] || collect($switches)->contains(fn ($switch) => $user->holds($switch, $company)), 404);

        return $company;
    }
}
