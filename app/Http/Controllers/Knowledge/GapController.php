<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Knowledge\FactDesk;
use App\Knowledge\Gaps;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Gap;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Gaps of the company's knowledge (S6 part 3, system plan A11;
 * docs/KNOWLEDGE.md "Knowledge desk, part 3"): the open questions, facts no
 * source backs any more and products without a datasheet, each with where it
 * came from.
 *
 * Who: the desk people see them (FactDesk::canSee); K1 "Edit facts and
 * sources" looks again, marks a gap as not a gap and opens it again.
 * Everyone else gets "not found".
 */
class GapController extends Controller
{
    public const SHOW = ['open', 'dismissed', 'closed'];

    public const PER_PAGE = 50;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $filter = $this->filter($request, $company);
        $scope = fn ($q) => $q->where('tenant_id', $company->id)
            ->when($filter['family'], fn ($q, $v) => $q->where('catalog_family_id', $v))
            ->when($filter['kind'], fn ($q, $v) => $q->where('kind', $v));

        $counts = Gap::query()->tap($scope)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $open = Gap::query()->where('tenant_id', $company->id)->where('status', 'open')
            ->selectRaw('catalog_family_id, kind, count(*) as n')->groupBy('catalog_family_id', 'kind')->get();
        $gaps = Gap::query()->tap($scope)->where('status', $filter['show'])->with('dismisser:id,name,is_super_admin')
            ->orderBy('id', $filter['show'] === 'open' ? 'asc' : 'desc')->cursorPaginate(self::PER_PAGE)->withQueryString();
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name', 'current_export_id', 'cards_at']);

        return view('knowledge.gaps.index', [
            'active' => 'gaps',
            'company' => $company,
            'filter' => $filter,
            'counts' => $counts,
            'byKind' => $open->groupBy('kind')->map(fn ($g) => (int) $g->sum('n')),
            'byFamily' => $open->groupBy('catalog_family_id')->map(fn ($g) => $g->pluck('n', 'kind')->map(fn ($n) => (int) $n)),
            'families' => $families,
            'gaps' => $gaps,
            'products' => $this->products($company, $gaps->pluck('site_id')->filter()->unique()->all()),
            'canEdit' => $request->user()->holds('K1', $company),
            // The desk people see every gap's discussion (Discussions::sees).
            'discussions' => \App\Work\Discussions::counts($company->id, 'gap', $gaps->pluck('id')->map(fn ($id) => (int) $id)->all()),
        ]);
    }

    /** Look at every family again now (also done after each build of the cards). */
    public function refresh(Request $request): RedirectResponse
    {
        $company = $this->desk($request, 'K1');
        $result = Gaps::tenant($company->id);
        $back = redirect()->route('knowledge.gaps');
        if ($result === null) {
            return $back->with('status', 'Gaps are being looked at right now. Reload the page in a moment.');
        }
        ActivityEntry::record('knowledge.gaps_checked', $company, after: ['families' => $result['families'], 'changed' => $result['written']]);

        return $back->with('status', $result['written'] > 0
            ? 'Looked again: '.number_format($result['written']).' '.($result['written'] === 1 ? 'gap' : 'gaps').' opened, changed or closed.'
            : 'Looked again: nothing changed.');
    }

    public function dismiss(Request $request, int $gap): RedirectResponse
    {
        $company = $this->desk($request, 'K1');
        $gap = Gap::query()->where('tenant_id', $company->id)->findOrFail($gap);
        $data = $request->validate(['reason' => ['required', 'string', 'max:'.Gap::REASON_MAX]], ['reason.required' => 'Say why this is not a gap.'], ['reason' => 'reason']);

        return redirect()->back(fallback: route('knowledge.gaps'))->with('status', Gaps::dismiss($gap, $request->user(), $company, $data['reason']));
    }

    public function reopen(Request $request, int $gap): RedirectResponse
    {
        $company = $this->desk($request, 'K1');
        $gap = Gap::query()->where('tenant_id', $company->id)->findOrFail($gap);

        return redirect()->back(fallback: route('knowledge.gaps', ['show' => 'dismissed']))->with('status', Gaps::reopen($gap, $request->user(), $company));
    }

    /** The company, when this person may open the desk (and, with $switch, hold it); else "not found". */
    private function desk(Request $request, ?string $switch = null): Tenant
    {
        $company = $this->company();
        abort_unless(FactDesk::canSee($request->user(), $company), 404);
        abort_if($switch && ! $request->user()->holds($switch, $company), 404);

        return $company;
    }

    /** @return array{show: string, family: ?int, kind: ?string} */
    private function filter(Request $request, Tenant $company): array
    {
        $family = ctype_digit((string) $request->query('family')) ? (int) $request->query('family') : null;
        if ($family && ! CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($family)->exists()) {
            $family = null;
        }

        return [
            'show' => in_array($request->query('show'), self::SHOW, true) ? $request->query('show') : 'open',
            'family' => $family,
            'kind' => array_key_exists((string) $request->query('kind'), Gap::KINDS) ? $request->query('kind') : null,
        ];
    }

    /** @return Collection<int, CatalogItem> each product's latest title and code */
    private function products(Tenant $company, array $siteIds): Collection
    {
        if ($siteIds === []) {
            return collect();
        }
        $latest = CatalogItem::query()->selectRaw('max(id)')->where('tenant_id', $company->id)->whereIn('site_id', $siteIds)->groupBy('site_id');

        return CatalogItem::query()->where('tenant_id', $company->id)->whereIn('id', $latest)->get(['site_id', 'title', 'sku'])->keyBy('site_id');
    }
}
