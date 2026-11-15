<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Knowledge\Screens;
use App\Knowledge\Cards;
use App\Knowledge\Drafter;
use App\Knowledge\Questions;
use App\Knowledge\Routing;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CardFact;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Draft;
use App\Models\Fact;
use App\Models\FactSource;
use App\Models\Statement;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A family's review cards in queue order, where each topic's cards go, and
 * the drafting of the family questions (S5 part 3, docs/KNOWLEDGE.md).
 * On the platform for the Super Admin, and on the knowledge desk
 * (App\Http\Controllers\Knowledge\FamilyController); the people who review
 * cards get them in the review app.
 */
class CardController extends Controller
{
    public const SHOW = ['waiting', 'changed', 'done', 'all'];

    public function index(Request $request, Tenant $company, int $family): View
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->with('currentExport')->findOrFail($family);
        $show = in_array($request->query('show'), self::SHOW, true) ? $request->query('show') : 'waiting';
        $topic = in_array($request->query('topic'), Routing::topicKeys(), true) ? $request->query('topic') : null;
        $kind = array_key_exists((string) $request->query('kind'), Card::KINDS) ? $request->query('kind') : null;

        $scope = fn ($q) => $q->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)
            ->when($topic, fn ($q) => $q->where('topic', $topic))
            ->when($kind, fn ($q) => $q->where('kind', $kind));
        $counts = Card::query()->tap($scope)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $cards = Card::query()->tap($scope)
            ->when($show === 'waiting', fn ($q) => $q->waiting())
            ->when(in_array($show, ['changed', 'done'], true), fn ($q) => $q->where('status', $show))
            ->queued()->cursorPaginate(25)->withQueryString();

        // Evidence of this page's cards: a few queries, whatever the page holds.
        $links = $cards->isEmpty() ? collect() : CardFact::query()->where('tenant_id', $company->id)->whereIn('card_id', $cards->pluck('id'))
            ->orderBy('id')->get(['card_id', 'fact_id'])->groupBy('card_id');
        $facts = $links->isEmpty() ? collect() : Fact::query()->where('tenant_id', $company->id)->whereIn('id', $links->flatten()->pluck('fact_id')->unique())
            ->get()->keyBy('id');
        $factLinks = $facts->isEmpty() ? collect() : FactSource::query()->where('tenant_id', $company->id)->whereIn('fact_id', $facts->keys())
            ->orderByDesc('agrees')->orderByDesc('rank')->orderBy('statement_id')->get()->groupBy('fact_id');
        $statements = $factLinks->isEmpty() ? collect() : Statement::query()->where('tenant_id', $company->id)
            ->whereIn('id', $factLinks->flatten()->pluck('statement_id'))->get(['id', 'attribute', 'value', 'unit', 'quote', 'page', 'catalog_source_id'])->keyBy('id');
        $sources = $statements->isEmpty() ? collect() : CatalogSource::query()->where('tenant_id', $company->id)
            ->whereIn('id', $statements->pluck('catalog_source_id')->unique())->get(['id', 'kind', 'url', 'host'])->keyBy('id');
        $siteIds = $cards->pluck('site_id')->merge($facts->pluck('site_id'))->filter()->unique()->values();

        return view('platform.cards.index', [
            'active' => Screens::nav($company),
            'company' => $company,
            'family' => $family,
            'export' => $family->currentExport,
            'summary' => Cards::summary($company->id, $family->id),
            'routing' => Routing::map($company->id),
            'draft' => Draft::query()->where('tenant_id', $company->id)->where('catalog_family_id', $family->id)->first(),
            'draftable' => $family->current_export_id ? count(Drafter::facts($company->id, $family->current_export_id)) : 0,
            'show' => $show,
            'topic' => $topic,
            'kind' => $kind,
            'counts' => $counts,
            'cards' => $cards,
            'links' => $links,
            'facts' => $facts,
            'factLinks' => $factLinks,
            'statements' => $statements,
            'sources' => $sources,
            'products' => $family->current_export_id && $siteIds->isNotEmpty()
                ? CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $family->current_export_id)
                    ->whereIn('site_id', $siteIds)->get(['site_id', 'title', 'sku'])->keyBy('site_id') : collect(),
        ]);
    }

    /** Draft the family questions with AI (it spends money: only on this press). */
    public function draft(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $back = redirect(Screens::route('families.cards', $company, $family->id));
        $result = Drafter::queue($family, $request->user());
        if ($result === 'no_export') {
            return $back->with('status', 'No complete export of this family yet. Send it from the site first.');
        }
        if ($result === 'no_facts') {
            return $back->with('status', 'Nothing to draft from yet: the family has no facts that its sources agree on. Read the sources first (step 4 on the family page).');
        }
        Drafter::requested($family, $result, $request->user());

        return $back->with('status', $result === 'busy'
            ? 'The questions are already being drafted.'
            : 'The '.count(Questions::ALL).' family questions are queued to be drafted. Answers appear here as each question is done, within a few minutes.');
    }

    /** Build the family's fact cards again now (they are also built after each cross-check). */
    public function build(Request $request, Tenant $company, int $family): RedirectResponse
    {
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->findOrFail($family);
        $back = redirect(Screens::route('families.cards', $company, $family->id));
        if (! $family->current_export_id) {
            return $back->with('status', 'No complete export of this family yet. Send it from the site first.');
        }
        $written = Cards::rebuild($family);
        if ($written === null) {
            return $back->with('status', 'The cards of this company are being built right now. Reload the page in a moment.');
        }
        ActivityEntry::record('knowledge.cards_built', $company, $family, after: ['family' => $family->name, 'changed' => $written]);

        return $back->with('status', $written > 0
            ? 'Cards built: '.number_format($written).' '.($written === 1 ? 'card' : 'cards').' added, updated or removed.'
            : 'Cards built: nothing changed.');
    }
}
