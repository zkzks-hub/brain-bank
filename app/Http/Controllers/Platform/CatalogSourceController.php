<?php

namespace App\Http\Controllers\Platform;

use App\Catalog\Sources;
use App\Http\Controllers\Controller;
use App\Jobs\FetchSources;
use App\Jobs\FindSources;
use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSnapshot;
use App\Models\CatalogSource;
use App\Models\SourceHost;
use App\Models\Tenant;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A company's sources and their snapshots, with the allowed source list
 * (system plan A9, docs/CATALOG.md "Sources and snapshots"). Super Admin only.
 */
class CatalogSourceController extends Controller
{
    public function index(Request $request, Tenant $company): View
    {
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name', 'current_export_id']);
        $family = $families->firstWhere('id', (int) $request->query('family'));
        $kind = array_key_exists((string) $request->query('kind'), CatalogSource::KINDS) ? $request->query('kind') : null;
        $status = array_key_exists((string) $request->query('status'), CatalogSource::STATUSES) ? $request->query('status') : null;
        $host = SourceHost::clean((string) $request->query('host')) ? strtolower((string) $request->query('host')) : null;

        $scope = fn ($q) => $q->where('tenant_id', $company->id)
            ->when($family, fn ($q) => $q->whereIn('site_id', CatalogItem::query()->select('site_id')
                ->where('tenant_id', $company->id)->where('catalog_export_id', (int) $family->current_export_id)))
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->when($host, fn ($q) => $q->where('host', $host));

        $counts = CatalogSource::query()->tap($scope)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $sources = CatalogSource::query()->tap($scope)->when($status, fn ($q) => $q->where('status', $status))
            ->with('latestSnapshot')->orderBy('id')->cursorPaginate(50)->withQueryString();

        $blocked = CatalogSource::query()->where('tenant_id', $company->id)->where('status', 'blocked')
            ->selectRaw('host, count(*) as n')->groupBy('host')->orderByDesc('n')->orderBy('host')->limit(12)->pluck('n', 'host');

        return view('platform.sources.index', [
            'active' => self::nav($company),
            'company' => $company,
            'families' => $families,
            'family' => $family,
            'kind' => $kind,
            'status' => $status,
            'host' => $host,
            'counts' => $counts,
            'sources' => $sources,
            'products' => self::products($company, $sources->pluck('site_id')->all()),
            'hosts' => SourceHost::query()->where('tenant_id', $company->id)->orderBy('host')->get(),
            'blocked' => $blocked,
        ]);
    }

    public function show(Tenant $company, int $source): View
    {
        $source = CatalogSource::query()->where('tenant_id', $company->id)->findOrFail($source);

        return view('platform.sources.show', [
            'active' => self::nav($company),
            'company' => $company,
            'source' => $source,
            'product' => self::products($company, [$source->site_id])[$source->site_id] ?? null,
            'snapshots' => CatalogSnapshot::query()->where('tenant_id', $company->id)->where('catalog_source_id', $source->id)->orderByDesc('id')->limit(100)->get(),
            'allowed' => SourceHost::allows(SourceHost::listFor($company->id), $source->host),
        ]);
    }

    /** Fetch an outside source again now. The site's own files come only from the site. */
    public function fetch(Tenant $company, int $source): RedirectResponse
    {
        $source = CatalogSource::query()->where('tenant_id', $company->id)->findOrFail($source);
        $back = redirect()->route('platform.companies.sources.show', [$company, $source->id]);
        if ($source->origin !== 'outside') {
            return $back->with('status', 'This file comes from the site. Send the family again from the site to refresh it.');
        }
        if (! SourceHost::allows(SourceHost::listFor($company->id), $source->host)) {
            return $back->with('status', "{$source->host} is not on the allowed list. Allow it first.");
        }
        $source->forceFill(['status' => 'waiting', 'attempts' => 0, 'error' => null, 'last_attempt_at' => null])->save();
        ActivityEntry::record('catalog.source_refetch_requested', $company, $source, after: ['url' => $source->url]);
        FetchSources::dispatch($company->id);

        return $back->with('status', 'Fetch queued. The new snapshot appears here within a minute or two.');
    }

    /** Download one stored copy. Always as an attachment, never shown inside Brain Bank. */
    public function download(Tenant $company, int $source, int $snapshot): StreamedResponse
    {
        $source = CatalogSource::query()->where('tenant_id', $company->id)->findOrFail($source);
        $snapshot = CatalogSnapshot::query()->where('tenant_id', $company->id)->where('catalog_source_id', $source->id)->findOrFail($snapshot);
        abort_unless(Storage::disk('tenant_files')->exists($snapshot->path), 404);
        ActivityEntry::record('catalog.snapshot_downloaded', $company, $source, after: ['url' => $source->url, 'sha256' => $snapshot->sha256]);

        return Storage::disk('tenant_files')->download($snapshot->path, $snapshot->downloadName($source), [
            'Content-Type' => str_contains($snapshot->mime, 'pdf') ? 'application/pdf' : 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** Add a host to the allowed list; its blocked sources start waiting. */
    public function allow(Request $request, Tenant $company): RedirectResponse
    {
        $host = SourceHost::clean((string) $request->input('host'));
        $back = redirect()->route('platform.companies.sources', $company);
        if (! $host) {
            return $back->withErrors(['host' => 'Enter a host such as impinj.com.'])->withInput();
        }
        if (SourceHost::query()->where('tenant_id', $company->id)->where('host', $host)->exists()) {
            return $back->with('status', "{$host} is already allowed.");
        }
        $entry = SourceHost::query()->create(['tenant_id' => $company->id, 'host' => $host, 'added_by' => $request->user()->id]);
        $changed = Sources::hostChanged($company->id, $host);
        ActivityEntry::record('catalog.source_host_added', $company, $entry, after: ['host' => $host, 'sources' => $changed]);

        return $back->with('status', "{$host} allowed.".($changed ? " {$changed} ".($changed === 1 ? 'source is' : 'sources are').' queued to be fetched.' : ''));
    }

    /** Take a host off the list. Snapshots already stored stay; nothing new is fetched from it. */
    public function disallow(Tenant $company, int $host): RedirectResponse
    {
        $entry = SourceHost::query()->where('tenant_id', $company->id)->findOrFail($host);
        $entry->delete();
        $changed = Sources::hostChanged($company->id, $entry->host);
        ActivityEntry::record('catalog.source_host_removed', $company, $entry, before: ['host' => $entry->host], after: ['sources' => $changed]);

        return redirect()->route('platform.companies.sources', $company)->with('status', "{$entry->host} removed. Snapshots already stored are kept.");
    }

    /** List the family's sources again from its current export (the family screen's step 3). */
    public function find(Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $back = redirect()->route('platform.companies.families.show', [$company, $family->id]);
        if (! $family->current_export_id) {
            return $back->with('status', 'No complete export of this family yet. Send it from the site first.');
        }
        if (in_array($family->sources_status, ['queued', 'running'], true) && $family->updated_at->gt(now()->subMinutes(10))) {
            return $back->with('status', 'The sources are already being listed.');
        }
        $family->forceFill(['sources_status' => 'queued', 'sources_error' => null])->save();
        ActivityEntry::record('catalog.sources_requested', $company, $family, after: ['family' => $family->name]);
        FindSources::dispatch($family->id);

        return $back->with('status', 'Listing the sources. Outside sources are then fetched in the background.');
    }

    /** Title and code of each product, from its latest export. */
    private static function products(Tenant $company, array $siteIds): array
    {
        if (! $siteIds) {
            return [];
        }

        return CatalogItem::query()->where('tenant_id', $company->id)->whereIn('site_id', array_unique($siteIds))
            ->orderByDesc('id')->get(['site_id', 'title', 'sku'])->unique('site_id')->keyBy('site_id')->all();
    }

    private static function nav(Tenant $company): string
    {
        return Workspace::current()?->tenant?->id === $company->id ? 'families' : 'companies';
    }
}
