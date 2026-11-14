<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\CatalogExport;
use App\Models\CatalogItem;
use App\Models\SiteConnector;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A company's site connection (system plan A13 and A20, docs/CONNECTOR.md):
 * the connector id and secret the site signs with, the site's address, the
 * on/off switch, and the exports received. Super Admin only.
 */
class SiteConnectorController extends Controller
{
    public function show(Tenant $company): View
    {
        return view('platform.site.show', [
            'active' => 'companies',
            'company' => $company,
            'connector' => SiteConnector::query()->where('tenant_id', $company->id)->first(),
            'exports' => CatalogExport::query()->where('tenant_id', $company->id)->orderByDesc('id')->cursorPaginate(25),
            'endpoint' => url('/api/connector'),
        ]);
    }

    public function update(Request $request, Tenant $company): RedirectResponse
    {
        $data = $request->validate([
            'site_url' => ['nullable', 'string', 'max:255', 'url:https,http'],
            'active' => ['boolean'],
        ]);
        $connector = SiteConnector::for($company);
        $connector->fill(['site_url' => $data['site_url'] ?? null, 'active' => (bool) ($data['active'] ?? false)]);
        [$before, $after] = ActivityEntry::changes($connector);
        if (! $after) {
            return redirect()->route('platform.companies.site', $company)->with('status', 'Nothing changed.');
        }
        $connector->save();
        ActivityEntry::record('connector.updated', $company, $connector, $before, $after);

        return redirect()->route('platform.companies.site', $company)->with('status', 'Site connection saved.');
    }

    /** A new secret, shown once. The old one stops working at once. */
    public function secret(Request $request, Tenant $company): RedirectResponse
    {
        $connector = SiteConnector::for($company);
        $first = ! $connector->hasSecret();
        $secret = $connector->makeSecret();
        $connector->save();
        ActivityEntry::record($first ? 'connector.secret_made' : 'connector.secret_replaced', $company, $connector,
            after: ['secret' => 'ending in '.$connector->secret_hint]);

        return redirect()->route('platform.companies.site', $company)
            ->with('connector_secret', $secret)
            ->with('status', $first ? 'Secret made.' : 'New secret made. The old one no longer works.');
    }

    public function export(Tenant $company, int $export): View
    {
        $export = CatalogExport::query()->where('tenant_id', $company->id)->findOrFail($export);

        return view('platform.site.export', [
            'active' => 'companies',
            'company' => $company,
            'export' => $export,
            'missing' => $export->status === 'receiving' ? $export->missingChunks() : [],
            'items' => CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                ->orderBy('id')->cursorPaginate(100),
        ]);
    }
}
