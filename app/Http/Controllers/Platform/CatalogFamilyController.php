<?php

namespace App\Http\Controllers\Platform;

use App\Catalog\Sources;
use App\Http\Controllers\Controller;
use App\Knowledge\Extractor;
use App\Knowledge\ReadingProgress;
use App\Knowledge\Screens;
use App\Jobs\CheckFamily;
use App\Models\ActivityEntry;
use App\Models\CatalogDefect;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The company's product families (system plan A5) and one family with its
 * products and defect report (A6). docs/CATALOG.md. On the platform for the Super Admin, and on
 * the knowledge desk inside the company (App\Http\Controllers\Knowledge\FamilyController
 * says who may do what there; App\Knowledge\Screens keeps links where the page is).
 */
class CatalogFamilyController extends Controller
{
    public function index(Tenant $company): View
    {
        return view('platform.families.index', [
            'active' => Screens::nav($company),
            'company' => $company,
            'families' => CatalogFamily::query()->where('tenant_id', $company->id)->with(['currentExport', 'latestExport'])
                ->orderBy('name')->orderBy('id')->get(),
        ]);
    }

    public function show(Request $request, Tenant $company, int $family): View
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->with(['currentExport', 'latestExport'])->findOrFail($family);
        $kind = array_key_exists((string) $request->query('kind'), CatalogDefect::KINDS) ? $request->query('kind') : null;
        $only = $kind !== null || $request->boolean('defects');
        $export = $family->currentExport;
        $report = $family->reportIsCurrent();

        $items = null;
        $defects = collect();
        $statuses = collect();
        if ($export) {
            $items = CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                ->when($only && $report, fn ($q) => $q->whereExists(fn ($d) => $d->from('catalog_defects')
                    ->whereColumn('catalog_defects.catalog_item_id', 'catalog_items.id')
                    ->where('catalog_defects.tenant_id', $company->id)->where('catalog_defects.catalog_export_id', $export->id)
                    ->when($kind, fn ($k) => $k->where('catalog_defects.kind', $kind))))
                ->orderBy('id')->cursorPaginate(50)->withQueryString();
            if ($report && $items->isNotEmpty()) {
                $defects = CatalogDefect::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                    ->whereIn('catalog_item_id', $items->pluck('id'))->orderBy('id')->get()
                    ->sortBy(fn ($d) => array_search($d->kind, array_keys(CatalogDefect::KINDS), true))->groupBy('catalog_item_id');
            }
            $statuses = CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                ->selectRaw('status, count(*) as n')->groupBy('status')->orderByDesc('n')->pluck('n', 'status');
        }

        return view('platform.families.show', [
            'active' => Screens::nav($company),
            'company' => $company,
            'family' => $family,
            'export' => $export,
            'report' => $report,
            'items' => $items,
            'defects' => $defects,
            'statuses' => $statuses,
            'sources' => $export ? Sources::summary($company->id, $export->id) : [],
            'reading' => $reading = $export ? Extractor::summary($company->id, $export->id) : null,
            'progress' => ReadingProgress::of($family, $reading),
            'facts' => $export ? \App\Knowledge\CrossCheck::summary($company->id, $export->id) : null,
            'cards' => $export ? \App\Knowledge\Cards::summary($company->id, $family->id) : null,
            'draftState' => \App\Models\Draft::query()->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)->first(),
            'kind' => $kind,
            'only' => $only,
        ]);
    }

    /**
     * News of the family's pipeline for the open page (public/js/live.js):
     * the steps that change while work runs, drawn by the same views as the
     * page, and whether to keep asking. Today step 4, the reading; the defect
     * report and the snapshots can join as more parts (docs/KNOWLEDGE.md "Live progress").
     */
    public function live(Request $request, Tenant $company, int $family): JsonResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->with('currentExport')->findOrFail($family);
        $export = $family->currentExport;
        $reading = $export ? Extractor::summary($company->id, $export->id) : null;
        $progress = ReadingProgress::of($family, $reading);
        $user = $request->user();

        return response()->json([
            'live' => $progress['live'],
            'every' => ReadingProgress::EVERY,
            'phase' => $progress['phase'],
            'message' => $progress['message'],
            'parts' => [
                'reading' => view('platform.families._reading', [
                    'company' => $company, 'family' => $family, 'export' => $export, 'reading' => $reading,
                    'progress' => $progress, 'canRun' => $user->holds('K1', $company),
                ])->render(),
            ],
        ]);
    }

    /** Make the defect report again (or for the first time) from the current export. */
    public function check(Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        if (! $family->current_export_id) {
            return redirect(Screens::route('families.show', $company, $family->id))
                ->with('status', 'No complete export of this family yet. Send it from the site first.');
        }
        if ($family->checkIsBusy()) {
            return redirect(Screens::route('families.show', $company, $family->id))->with('status', 'The check is already waiting or running.');
        }
        $family->forceFill(['check_status' => 'queued', 'check_error' => null])->save();
        ActivityEntry::record('catalog.check_requested', $company, $family, after: ['family' => $family->name]);
        CheckFamily::dispatch($family->id);

        return redirect(Screens::route('families.show', $company, $family->id))
            ->with('status', 'Check started. The report appears here within a minute or two.');
    }

    /** The defect report as a spreadsheet: one line per defect. */
    public function csv(Tenant $company, int $family): StreamedResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        abort_unless($family->reportIsCurrent(), 404);
        ActivityEntry::record('catalog.report_exported', $company, $family, after: ['family' => $family->name]);

        $query = DB::table('catalog_defects as d')
            ->join('catalog_items as i', 'i.id', '=', 'd.catalog_item_id')
            ->where('d.tenant_id', $company->id)->where('d.catalog_export_id', $family->checked_export_id)
            ->select(['d.id', 'd.kind', 'd.field', 'd.detail', 'i.site_id', 'i.title', 'i.sku', 'i.status', 'i.url']);
        $cell = fn ($v) => ($v = (string) $v) !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$v : $v;

        return response()->streamDownload(function () use ($query, $cell) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['site_id', 'product', 'code', 'status', 'url', 'defect', 'field', 'detail'], escape: '');
            foreach ($query->lazyById(500, 'd.id', 'id') as $row) {
                fputcsv($out, array_map($cell, [$row->site_id, $row->title, $row->sku, $row->status, $row->url,
                    CatalogDefect::KINDS[$row->kind] ?? $row->kind, $row->field, $row->detail]), escape: '');
            }
            fclose($out);
        }, 'defects-'.$family->slug.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
