<?php

namespace App\Http\Controllers\Publish;

use App\Http\Controllers\Controller;
use App\Models\CatalogExport;
use App\Models\CatalogItem;
use App\Models\SiteBatch;
use App\Models\SiteBatchItem;
use App\Models\SiteConnector;
use App\Models\Tenant;
use App\Publishing\PublicCopy;
use App\Publishing\SiteSync;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Site sync inside the current company (S9 part 2, system plan A13;
 * docs/SITE-SYNC.md): what the company's site shows, the change batch that
 * waits for it, the batches applied and undone there (with the site user who
 * did it), and the latest exports the site sent.
 *
 * Who: the Super Admin, CEOs, and anyone with W1 or W2 see it (everyone else
 * gets "not found"); W1 prepares a full batch. Applying and undoing happen on
 * the site, with the connector plugin.
 */
class SiteSyncController extends Controller
{
    public const HISTORY = 20;

    public const PER_PAGE = 100;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $tenant = $company->id;

        return view('site-sync.index', [
            'active' => 'site-sync',
            'company' => $company,
            'connector' => SiteConnector::query()->where('tenant_id', $tenant)->first(),
            'shown' => SiteSync::shown($tenant),
            // The public database may be out of reach: the page still opens and says so.
            'stats' => rescue(fn () => PublicCopy::stats($tenant) ?? false, null, false),
            'ready' => SiteSync::ready($tenant),
            'working' => SiteSync::working($tenant),
            'batches' => SiteBatch::query()->where('tenant_id', $tenant)->where('status', '!=', 'replaced')->with('preparer:id,name,is_super_admin')
                ->orderByDesc('id')->cursorPaginate(self::HISTORY)->withQueryString(),
            'replaced' => SiteBatch::query()->where('tenant_id', $tenant)->where('status', 'replaced')->count(),
            'exports' => CatalogExport::query()->where('tenant_id', $tenant)->orderByDesc('id')->limit(5)->get(),
            'canPrepare' => SiteSync::canPrepare($request->user(), $company),
        ]);
    }

    public function show(Request $request, int $batch): View
    {
        $company = $this->desk($request);
        $batch = SiteBatch::query()->where('tenant_id', $company->id)->whereKey($batch)->with('preparer:id,name,is_super_admin')->first();
        abort_unless($batch, 404);
        $show = in_array($request->query('show'), array_keys(SiteBatchItem::ACTIONS), true) ? $request->query('show') : null;

        $items = SiteBatchItem::query()->where('tenant_id', $company->id)->where('site_batch_id', $batch->id)
            ->when($show, fn ($q) => $q->where('action', $show))
            ->orderBy('id')->cursorPaginate(self::PER_PAGE)->withQueryString();

        return view('site-sync.batch', [
            'active' => 'site-sync',
            'company' => $company,
            'batch' => $batch,
            'show' => $show,
            'items' => $items,
            'products' => $this->products($company, collect($items->items())->pluck('site_id')->all()),
            'undoable' => SiteSync::undoable($company->id)?->id === $batch->id,
        ]);
    }

    /** A full batch: every product of the public copy is sent again, and the site clears products the batch does not name. */
    public function full(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(SiteSync::canPrepare($request->user(), $company), 404);
        $batch = SiteSync::prepare($company->id, $request->user(), true);

        return redirect()->route('site-sync.batch', $batch->id)
            ->with('status', "Change batch {$batch->number} is ready. It waits for someone on the site to apply it with the connector plugin.");
    }

    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(SiteSync::canSee($request->user(), $company), 404);

        return $company;
    }

    /** @return Collection<int, CatalogItem> each product's latest title, code and address */
    private function products(Tenant $company, array $siteIds): Collection
    {
        if ($siteIds === []) {
            return collect();
        }
        $latest = CatalogItem::query()->selectRaw('max(id)')->where('tenant_id', $company->id)->whereIn('site_id', $siteIds)->groupBy('site_id');

        return CatalogItem::query()->where('tenant_id', $company->id)->whereIn('id', $latest)->get(['site_id', 'title', 'sku', 'url'])->keyBy('site_id');
    }
}
