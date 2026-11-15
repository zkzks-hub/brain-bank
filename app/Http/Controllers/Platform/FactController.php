<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Jobs\CrossCheckFacts;
use App\Knowledge\Attributes;
use App\Knowledge\CrossCheck;
use App\Models\ActivityEntry;
use App\Models\AttributeSynonym;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Fact;
use App\Models\FactCheck;
use App\Models\FactSource;
use App\Models\Statement;
use App\Models\Tenant;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A family's facts after the cross-check, conflicts first, and the company's
 * list of attribute names that mean the same (S5 part 2, docs/KNOWLEDGE.md).
 * Super Admin only.
 */
class FactController extends Controller
{
    public const SHOW = ['conflict', 'agree', 'single', 'none', 'all'];

    public function index(Request $request, Tenant $company, int $family): View
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->with('currentExport')->findOrFail($family);
        $export = $family->currentExport;
        $summary = $export ? CrossCheck::summary($company->id, $export->id) : null;
        $show = in_array($request->query('show'), self::SHOW, true) ? $request->query('show')
            : (($summary['agreements']['conflict'] ?? 0) > 0 ? 'conflict' : 'all');
        $kind = array_key_exists((string) $request->query('kind'), Statement::KINDS) ? $request->query('kind') : null;
        $product = ctype_digit((string) $request->query('product')) ? (int) $request->query('product') : null;
        $name = is_string($request->query('name')) && $request->query('name') !== '' ? mb_substr($request->query('name'), 0, Attributes::MAX) : null;

        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $company->id)->where('catalog_export_id', (int) $export?->id);
        $scope = fn ($q) => $q->where('tenant_id', $company->id)->whereIn('site_id', $items)
            ->when($product, fn ($q) => $q->where('site_id', $product))
            ->when($kind, fn ($q) => $q->where('kind', $kind))
            ->when($name, fn ($q) => $q->where('attribute_key', $name));

        $counts = Fact::query()->tap($scope)->selectRaw('agreement, count(*) as n')->groupBy('agreement')->pluck('n', 'agreement')->map(fn ($n) => (int) $n);
        $facts = Fact::query()->tap($scope)->when($show !== 'all', fn ($q) => $q->where('agreement', $show))
            ->orderBy('id')->cursorPaginate(50)->withQueryString();

        // The statements behind the facts of this page: three queries, whatever the page holds.
        $links = $facts->isEmpty() ? collect() : FactSource::query()->where('tenant_id', $company->id)->whereIn('fact_id', $facts->pluck('id'))
            ->orderByDesc('rank')->orderByDesc('agrees')->orderBy('statement_id')->get()->groupBy('fact_id');
        $statements = $links->isEmpty() ? collect() : Statement::query()->where('tenant_id', $company->id)->whereIn('id', $links->flatten()->pluck('statement_id'))
            ->get(['id', 'attribute', 'value', 'unit', 'quote', 'page', 'catalog_source_id'])->keyBy('id');
        $sources = $statements->isEmpty() ? collect() : CatalogSource::query()->where('tenant_id', $company->id)->whereIn('id', $statements->pluck('catalog_source_id')->unique())
            ->get(['id', 'kind', 'url', 'host'])->keyBy('id');

        $siteIds = $facts->pluck('site_id')->push($product)->filter()->unique()->values()->all();

        return view('platform.facts.index', [
            'active' => Workspace::current()?->tenant?->id === $company->id ? 'families' : 'companies',
            'company' => $company,
            'family' => $family,
            'export' => $export,
            'summary' => $summary,
            'show' => $show,
            'kind' => $kind,
            'product' => $product,
            'name' => $name,
            'counts' => $counts,
            'facts' => $facts,
            'links' => $links,
            'statements' => $statements,
            'sources' => $sources,
            'products' => $export ? CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $export->id)
                ->whereIn('site_id', $siteIds)->get(['site_id', 'title', 'sku'])->keyBy('site_id') : collect(),
            'failed' => $export ? FactCheck::query()->where('tenant_id', $company->id)->whereIn('site_id', $items)->where('status', 'failed')
                ->orderBy('id')->limit(10)->get(['site_id', 'error']) : collect(),
            'names' => $export ? Fact::query()->where('tenant_id', $company->id)->whereIn('site_id', $items)->where('kind', 'spec')
                ->selectRaw("attribute_key, count(*) as n, sum(agreement = 'single') as singles")->groupBy('attribute_key')
                ->orderBy('attribute_key')->limit(300)->get() : collect(),
            'synonyms' => AttributeSynonym::query()->where('tenant_id', $company->id)->orderBy('alias_key')->limit(AttributeSynonym::LIMIT)->get(),
        ]);
    }

    /** Build the facts of every product of the family again (after a change of Brain Bank's rules, or to retry failed ones). */
    public function check(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $back = redirect()->route('platform.companies.families.facts', [$company, $family->id]);
        if (! $family->current_export_id) {
            return $back->with('status', 'No complete export of this family yet. Send it from the site first.');
        }

        $products = CrossCheck::markFamily($family);
        ActivityEntry::record('knowledge.crosscheck_requested', $company, $family, after: ['products' => $products, 'family' => $family->name]);
        CrossCheckFacts::dispatch($company->id);

        return $back->with('status', number_format($products).' '.($products === 1 ? 'product is' : 'products are').' queued to be cross-checked again. The facts update within a minute or two.');
    }

    /** Add a name to the company's list: sources that write $alias mean $target. */
    public function addName(Request $request, Tenant $company): RedirectResponse
    {
        $data = $request->validate([
            'alias' => ['required', 'string', 'max:'.Attributes::MAX],
            'target' => ['required', 'string', 'max:'.Attributes::MAX],
            'family' => ['nullable', 'integer'],
        ], [], ['alias' => 'name as the sources write it', 'target' => 'same as']);
        $back = $this->back($company, $data['family'] ?? null);

        $map = AttributeSynonym::map($company->id);
        $aliasKey = Attributes::base($data['alias']);
        $targetBase = Attributes::base($data['target']);
        if ($aliasKey === '' || $targetBase === '') {
            return $back->withErrors(['alias' => 'Write each name with letters or digits.'])->withInput();
        }
        if (Attributes::key($data['alias'], $map) === Attributes::key($data['target'], $map)) {
            return $back->withErrors(['alias' => 'These names are already read as the same attribute.'])->withInput();
        }
        $existing = AttributeSynonym::query()->where('tenant_id', $company->id)->where('alias_key', $aliasKey)->first();
        if (! $existing && count($map) >= AttributeSynonym::LIMIT) {
            return $back->withErrors(['alias' => 'The list holds at most '.AttributeSynonym::LIMIT.' names. Remove one first.'])->withInput();
        }
        $targetKey = $map[$targetBase] ?? $targetBase; // a name already on the list: point at what it means, never at another alias

        $synonym = AttributeSynonym::query()->updateOrCreate(['tenant_id' => $company->id, 'alias_key' => $aliasKey], [
            'target_key' => $targetKey, 'alias' => trim($data['alias']), 'target' => trim($data['target']), 'added_by' => $request->user()->id,
        ]);
        // Names that meant the alias now mean the target, so no name points at another alias.
        AttributeSynonym::query()->where('tenant_id', $company->id)->where('target_key', $aliasKey)
            ->update(['target_key' => $targetKey, 'target' => trim($data['target']), 'updated_at' => now()]);

        ActivityEntry::record('knowledge.attribute_name_added', $company, $synonym, before: $existing ? ['name' => $existing->alias, 'same_as' => $existing->target] : [],
            after: ['name' => $synonym->alias, 'same_as' => $synonym->target]);
        $products = $this->rebuild($company);

        return $back->with('status', '"'.$synonym->alias.'" is now read as "'.$synonym->target.'". '.$this->rebuilding($products));
    }

    public function removeName(Request $request, Tenant $company, int $name): RedirectResponse
    {
        $synonym = AttributeSynonym::query()->where('tenant_id', $company->id)->findOrFail($name);
        $back = $this->back($company, $request->integer('family') ?: null);
        $synonym->delete();
        ActivityEntry::record('knowledge.attribute_name_removed', $company, $synonym, before: ['name' => $synonym->alias, 'same_as' => $synonym->target]);
        $products = $this->rebuild($company);

        return $back->with('status', '"'.$synonym->alias.'" is its own attribute again. '.$this->rebuilding($products));
    }

    private function rebuild(Tenant $company): int
    {
        $products = CrossCheck::markCompany($company->id);
        if ($products > 0) {
            CrossCheckFacts::dispatch($company->id);
        }

        return $products;
    }

    private function rebuilding(int $products): string
    {
        return $products > 0
            ? 'The facts of '.number_format($products).' '.($products === 1 ? 'product are' : 'products are').' being built again.'
            : 'No product has facts yet.';
    }

    /** Back to the family's facts the request came from, or to the families. */
    private function back(Tenant $company, ?int $family): RedirectResponse
    {
        if ($family && CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($family)->exists()) {
            return redirect()->route('platform.companies.families.facts', [$company, $family]);
        }

        return redirect()->route('platform.companies.families', $company);
    }

    /** For the source column: "Datasheet, page 2". */
    public static function where(?CatalogSource $source, ?Statement $statement): string
    {
        return (CatalogSource::KINDS[$source?->kind] ?? 'Source').($statement?->page ? ', page '.$statement->page : '');
    }
}
