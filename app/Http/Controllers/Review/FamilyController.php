<?php

namespace App\Http\Controllers\Review;

use App\Http\Controllers\Controller;
use App\Knowledge\Adding;
use App\Knowledge\FamilySummary;
use App\Knowledge\Review;
use App\Knowledge\Testing;
use App\Models\CatalogFamily;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The review app's families (S7 part 2, system plan B3; docs/KNOWLEDGE.md
 * "Review app, part 2"), phone first: every family of the company, and one
 * family's summary: what we know, coverage, gaps, with Review, Add and Test.
 *
 * Who: the Super Admin inside a company, and the company's active people with
 * R1 (review), R2 (add) or R3 (test). Everyone else gets "not found".
 */
class FamilyController extends Controller
{
    public const FIND_MAX = 80;

    public function index(Request $request): View
    {
        [$user, $company] = self::person($request);
        $find = trim((string) $request->query('find', ''));
        $find = mb_substr($find, 0, self::FIND_MAX);

        return view('review.families.index', [
            'active' => 'review',
            'company' => $company,
            'find' => $find,
            'families' => FamilySummary::families($user, $company, $find),
            'canReview' => Review::canReview($user, $company),
            'canAdd' => Adding::canAdd($user, $company),
        ]);
    }

    public function show(Request $request, int $family): View
    {
        [$user, $company] = self::person($request);
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->findOrFail($family);

        return view('review.families.show', [
            'active' => 'review',
            'company' => $company,
            'family' => $family,
            'summary' => FamilySummary::for($family, $user, $company),
            'canReview' => Review::canReview($user, $company),
            'canAdd' => Adding::canAdd($user, $company),
            'canTest' => Testing::canTest($user, $company),
            'tests' => Testing::canSee($user, $company) ? Testing::counts($company->id, $family->id) : null,
            'onBehalf' => Review::onBehalf($user, $company),
            'open' => Review::open($user, $company),
        ]);
    }

    /** @return array{0: User, 1: Tenant} */
    public static function person(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless(Review::canOpen($request->user(), $company), 404);

        return [$request->user(), $company];
    }
}
