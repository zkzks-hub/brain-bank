<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Knowledge\Screens;
use App\Knowledge\Extractor;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Statement;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Statements read from a family's sources and the quote check's result
 * (S5 part 1, docs/KNOWLEDGE.md). On the platform for the Super Admin, and on the
 * knowledge desk (App\Http\Controllers\Knowledge\FamilyController).
 */
class StatementController extends Controller
{
    public function index(Request $request, Tenant $company, int $family): View
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->with('currentExport')->findOrFail($family);
        $export = $family->currentExport;
        $result = $request->query('result') === 'dropped' ? 'dropped' : 'verified';
        $kind = array_key_exists((string) $request->query('kind'), Statement::KINDS) ? $request->query('kind') : null;
        $reason = $result === 'dropped' && array_key_exists((string) $request->query('reason'), Statement::REASONS) ? $request->query('reason') : null;
        $product = ctype_digit((string) $request->query('product')) ? (int) $request->query('product') : null;

        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $company->id)->where('catalog_export_id', (int) $export?->id);
        // Statements of the latest copy of each source only: an older copy's reading is history.
        $current = fn ($q) => $q->from('statements')
            ->join('catalog_sources', fn ($j) => $j->on('catalog_sources.id', '=', 'statements.catalog_source_id')
                ->on('catalog_sources.latest_snapshot_id', '=', 'statements.catalog_snapshot_id'))
            ->where('statements.tenant_id', $company->id)->where('catalog_sources.tenant_id', $company->id)
            ->whereIn('statements.site_id', $items)
            ->when($product, fn ($q) => $q->where('statements.site_id', $product))
            ->when($kind, fn ($q) => $q->where('statements.kind', $kind));

        $counts = Statement::query()->tap($current)->selectRaw('statements.result, count(*) as n')->groupBy('statements.result')
            ->pluck('n', 'result')->map(fn ($n) => (int) $n);
        $reasons = $result === 'dropped'
            ? Statement::query()->tap($current)->where('statements.result', 'dropped')->selectRaw('statements.reason, count(*) as n')
                ->groupBy('statements.reason')->pluck('n', 'reason')->map(fn ($n) => (int) $n)
            : collect();

        $statements = Statement::query()->tap($current)->select('statements.*')->where('statements.result', $result)
            ->when($reason, fn ($q) => $q->where('statements.reason', $reason))
            ->with('source:id,kind,url,host')
            ->orderBy('statements.id')->cursorPaginate(50)->withQueryString();

        $attention = Extraction::query()->where('tenant_id', $company->id)->whereIn('site_id', $items)
            ->whereIn('status', ['failed', 'skipped', 'waiting'])
            ->whereExists(fn ($q) => $q->from('catalog_sources')->whereColumn('catalog_sources.id', 'extractions.catalog_source_id')
                ->whereColumn('catalog_sources.latest_snapshot_id', 'extractions.catalog_snapshot_id'))
            ->with('source:id,kind,url,host')->orderByRaw("status = 'waiting' desc")->orderBy('id')->limit(20)->get();

        $siteIds = $statements->pluck('site_id')->merge($attention->pluck('site_id'))->push($product)->filter()->unique()->values()->all();

        return view('platform.statements.index', [
            'active' => Screens::nav($company),
            'company' => $company,
            'family' => $family,
            'export' => $export,
            'summary' => $export ? Extractor::summary($company->id, $export->id) : null,
            'result' => $result,
            'kind' => $kind,
            'reason' => $reason,
            'product' => $product,
            'counts' => $counts,
            'reasons' => $reasons,
            'statements' => $statements,
            'attention' => $attention,
            'products' => $export ? CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                ->whereIn('site_id', $siteIds)->get(['site_id', 'title', 'sku'])->keyBy('site_id') : collect(),
        ]);
    }

    /** Read every stored source of the family that has not been read yet (the family screen's step 4). */
    public function extract(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $back = redirect(Screens::route('families.show', $company, $family->id));
        if (! $family->current_export_id) {
            return $back->with('status', 'No complete export of this family yet. Send it from the site first.');
        }

        if ($family->readingIsPaused()) {
            return $back->with('status', 'Reading is stopped. Press Resume reading to go on.');
        }

        $counts = Extractor::queueFamily($family, $request->user());
        Extractor::requested($family, $counts, $request->user());

        return $back->with('status', match (true) {
            $counts['sources'] === 0 => 'No stored source to read yet. Wait for step 3 to store the sources.',
            $counts['queued'] > 0 => number_format($counts['queued']).' '.($counts['queued'] === 1 ? 'source is' : 'sources are')
                .' queued to be read. Statements appear as each one is read, a few a minute.',
            $counts['busy'] > 0 => 'Reading is already under way: '.number_format($counts['busy']).' '.($counts['busy'] === 1 ? 'source' : 'sources').' left.',
            default => 'Every stored source is read. A source is read again when a new copy of it is stored.',
        });
    }

    /** Stop reading the family's sources: the part being read is saved, the rest waits for Resume. */
    public function pause(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);

        return redirect(Screens::route('families.show', $company, $family->id))->with('status', Extractor::pause($family, $request->user())
            ? 'Reading stopped. The source being read is saved first; nothing that was read is lost. Press Resume reading to go on.'
            : 'Reading was already stopped.');
    }

    /** Go on reading the family's sources from where it stopped. */
    public function resume(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $counts = Extractor::resume($family, $request->user());

        return redirect(Screens::route('families.show', $company, $family->id))->with('status', match (true) {
            $counts === null => 'Reading was not stopped.',
            $counts['queued'] + $counts['busy'] > 0 => 'Reading goes on: '.number_format($counts['queued'] + $counts['busy']).' '
                .($counts['queued'] + $counts['busy'] === 1 ? 'source' : 'sources').' left. This step shows the progress as it happens.',
            default => 'Reading resumed. Every stored source is read.',
        });
    }

    /** For the source column: "Datasheet, page 2". */
    public static function where(Statement $statement): string
    {
        $kind = CatalogSource::KINDS[$statement->source?->kind] ?? 'Source';

        return $kind.($statement->page ? ', page '.$statement->page : '');
    }
}
