<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Knowledge\Attributes;
use App\Knowledge\Cards;
use App\Knowledge\FactDesk;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Fact;
use App\Models\FactEvent;
use App\Models\FactSource;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\Policy;
use App\Publishing\PublicCopy;
use App\Work\Discussions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The knowledge desk's facts (S6, system plan A7 and A8; docs/KNOWLEDGE.md
 * "Knowledge desk"), inside the current company: the list with its filters
 * and the bulk approval of manufacturer specs, and one fact with its sources,
 * its quotes, its full history and the decisions on it.
 *
 * Who: the Super Admin, the company's CEOs and anyone with a knowledge switch
 * see the desk; K1 decides, K2 approves in bulk, K3 makes public; anyone who
 * sees a fact can keep it internal. Everyone else gets "not found".
 */
class FactController extends Controller
{
    /** The tabs: "review" is what waits for a person (not reviewed, and changed since review). */
    public const TABS = ['review', 'changed', 'approved', 'corrected', 'rejected', 'all'];

    public const PER_PAGE = 50;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $filter = $this->filter($request, $company);
        $base = $this->query($company, $filter);
        $tab = in_array($request->query('show'), self::TABS, true) ? $request->query('show') : 'review';
        $bulk = $request->query('view') === 'bulk' && $request->user()->holds('K2', $company);

        $counts = (clone $base)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);
        $list = $bulk ? FactDesk::bulkScope(clone $base) : $this->tab(clone $base, $tab);
        $facts = $list->orderBy('id')->cursorPaginate(self::PER_PAGE)->withQueryString();

        return view('knowledge.facts.index', [
            'active' => 'facts',
            'company' => $company,
            'filter' => $filter,
            'tab' => $tab,
            'bulk' => $bulk,
            'counts' => $counts,
            'facts' => $facts,
            'products' => $this->products($company, $facts->pluck('site_id')->push($filter['product'])->filter()->unique()->all()),
            'families' => CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->orderBy('name')->get(['id', 'name']),
            'bulkCount' => $request->user()->holds('K2', $company) ? FactDesk::bulkScope(clone $base)->count() : 0,
            'canBulk' => $request->user()->holds('K2', $company),
        ]);
    }

    public function show(Request $request, int $fact): View
    {
        $company = $this->desk($request);
        $fact = Fact::query()->where('tenant_id', $company->id)->findOrFail($fact);
        $user = $request->user();

        $links = FactSource::query()->where('tenant_id', $company->id)->where('fact_id', $fact->id)
            ->orderByDesc('agrees')->orderByDesc('rank')->orderBy('statement_id')->get();
        $statements = Statement::query()->where('tenant_id', $company->id)->whereIn('id', $links->pluck('statement_id'))
            ->get(['id', 'attribute', 'value', 'unit', 'quote', 'page', 'catalog_source_id', 'created_at'])->keyBy('id');
        $sources = CatalogSource::query()->where('tenant_id', $company->id)->whereIn('id', $links->pluck('catalog_source_id')->unique())
            ->get(['id', 'kind', 'url', 'host'])->keyBy('id');
        $events = FactEvent::query()->where('tenant_id', $company->id)->where('fact_id', $fact->id)->with('user:id,name,is_super_admin')
            ->orderByDesc('id')->cursorPaginate(30)->withQueryString();

        $families = CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')
            ->whereIn('current_export_id', CatalogItem::query()->select('catalog_export_id')->where('tenant_id', $company->id)->where('site_id', $fact->site_id))
            ->orderBy('name')->get(['id', 'name']);

        return view('knowledge.facts.show', [
            'active' => 'facts',
            'company' => $company,
            'fact' => $fact,
            'product' => $this->products($company, [$fact->site_id])[$fact->site_id] ?? null,
            'families' => $families,
            'links' => $links,
            'statements' => $statements,
            'sources' => $sources,
            'events' => $events,
            'card' => Card::query()->where('tenant_id', $company->id)->where('card_key', Cards::key($fact->id))->first(['id', 'status', 'kind', 'topic', 'reviewed_at']),
            'reviewer' => $fact->reviewed_by ? User::query()->find($fact->reviewed_by, ['id', 'name', 'is_super_admin']) : null,
            'holder' => $fact->held_internal_by ? (User::query()->whereKey($fact->held_internal_by)->value('name') ?? 'A reviewer') : null,
            'canDecide' => $user->holds('K1', $company),
            'canPublish' => $user->holds('K3', $company),
            'kindAllowed' => in_array($fact->kind, Policy::publicKinds($company), true),
            'policySigned' => Policy::current($company) !== null,
            // The public database may be out of reach: the fact page still opens, without this line.
            'inPublic' => $fact->visibility === 'public' ? rescue(fn () => PublicCopy::rows($company->id, [$fact->id])[$fact->id] ?? null, null) : null,
            'canBulk' => $user->holds('K2', $company),
            'discussion' => Discussions::linkFor($user, $company, $fact),
        ]);
    }

    /** Approve, correct, reject, or send back for review (K1). */
    public function decide(Request $request, int $fact): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless($request->user()->holds('K1', $company), 404);
        $fact = Fact::query()->where('tenant_id', $company->id)->findOrFail($fact);
        $data = $request->validate([
            'action' => ['required', 'in:approve,correct,reject,draft'],
            'value' => ['nullable', 'string', 'max:500'],
            'unit' => ['nullable', 'string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:'.FactDesk::REASON_MAX],
        ], [], ['value' => 'true value', 'unit' => 'unit', 'reason' => 'reason']);

        $message = FactDesk::decide($fact, $request->user(), $company, $data['action'], $data);

        return redirect()->route('knowledge.facts.show', $fact->id)->with('status', $message);
    }

    /** Make public (K3) or keep internal (anyone who sees the fact). */
    public function visibility(Request $request, int $fact): RedirectResponse
    {
        $company = $this->desk($request);
        $fact = Fact::query()->where('tenant_id', $company->id)->findOrFail($fact);
        $data = $request->validate([
            'visibility' => ['required', 'in:public,internal'],
            'reason' => ['nullable', 'string', 'max:'.FactDesk::REASON_MAX],
        ]);
        abort_if($data['visibility'] === 'public' && ! $request->user()->holds('K3', $company), 404);

        $message = FactDesk::visibility($fact, $request->user(), $company, $data['visibility'], $data['reason'] ?? null);

        return redirect()->route('knowledge.facts.show', $fact->id)->with('status', $message);
    }

    /** Approve manufacturer specs in one go (K2): the ticked ones, or every one the filters show. */
    public function bulk(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless($request->user()->holds('K2', $company), 404);
        $data = $request->validate([
            'scope' => ['required', 'in:ticked,all'],
            'ids' => ['array', 'max:'.FactDesk::PICK_MAX],
            'ids.*' => ['integer', 'min:1'],
        ], ['ids.max' => 'Tick at most '.FactDesk::PICK_MAX.' facts at a time.']);
        $filter = $this->filter($request, $company);
        $back = redirect()->route('knowledge.facts', array_filter($filter) + ['view' => 'bulk']);

        if ($data['scope'] === 'ticked') {
            $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));
            if ($ids === []) {
                return $back->withErrors(['ids' => 'Tick at least one fact, or approve all of them.']);
            }
            $query = Fact::query()->whereIn('id', $ids);
        } else {
            $query = $this->query($company, $filter);
        }

        $result = FactDesk::bulkApprove($company, $request->user(), $query, ['scope' => $data['scope']] + array_filter($filter));
        if ($result['approved'] === 0) {
            return $back->with('status', 'Nothing was approved: none of these facts can be approved in bulk any more.');
        }
        $message = number_format($result['approved']).' '.($result['approved'] === 1 ? 'fact is' : 'facts are').' approved.'
            .($result['more'] > 0 ? ' '.number_format($result['more']).' more wait: press Approve all again.' : '');

        return $back->with('status', $message)->with('bulk_batch', $result['batch']);
    }

    /** Undo a bulk approval (K2): facts nobody touched since go back for review. */
    public function undo(Request $request, string $batch): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless($request->user()->holds('K2', $company), 404);
        abort_unless(preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/', $batch) === 1, 404);

        $result = FactDesk::undoBulk($company, $request->user(), $batch);
        abort_if($result['undone'] === 0 && $result['kept'] === 0, 404);
        $message = number_format($result['undone']).' '.($result['undone'] === 1 ? 'fact is' : 'facts are').' back for review.'
            .($result['kept'] > 0 ? ' '.number_format($result['kept']).' changed since and '.($result['kept'] === 1 ? 'was' : 'were').' left as '.($result['kept'] === 1 ? 'it is.' : 'they are.') : '');

        return redirect()->back(fallback: route('knowledge.facts'))->with('status', $message);
    }

    /** The company of the request, when this person may open the desk; else "not found". */
    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(FactDesk::canSee($request->user(), $company), 404);

        return $company;
    }

    /** @return array{family: ?int, agreement: ?string, kind: ?string, visibility: ?string, product: ?int, name: ?string} */
    private function filter(Request $request, Tenant $company): array
    {
        $family = ctype_digit((string) $request->input('family')) ? (int) $request->input('family') : null;
        if ($family && ! CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($family)->whereNotNull('current_export_id')->exists()) {
            $family = null;
        }
        $name = $request->input('name');

        return [
            'family' => $family,
            'agreement' => array_key_exists((string) $request->input('agreement'), Fact::AGREEMENTS) ? $request->input('agreement') : null,
            'kind' => array_key_exists((string) $request->input('kind'), Statement::KINDS) ? $request->input('kind') : null,
            'visibility' => array_key_exists((string) $request->input('visibility'), Fact::VISIBILITIES) ? $request->input('visibility') : null,
            'product' => ctype_digit((string) $request->input('product')) ? (int) $request->input('product') : null,
            'name' => is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, Attributes::MAX) : null,
        ];
    }

    private function query(Tenant $company, array $filter): Builder
    {
        return Fact::query()->where('tenant_id', $company->id)
            ->when($filter['family'], fn ($q, $family) => $q->whereIn('site_id', CatalogItem::query()->select('site_id')->where('tenant_id', $company->id)
                ->where('catalog_export_id', CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($family)->value('current_export_id'))))
            ->when($filter['agreement'], fn ($q, $v) => $q->where('agreement', $v))
            ->when($filter['kind'], fn ($q, $v) => $q->where('kind', $v))
            ->when($filter['visibility'], fn ($q, $v) => $q->where('visibility', $v))
            ->when($filter['product'], fn ($q, $v) => $q->where('site_id', $v))
            ->when($filter['name'], fn ($q, $v) => $q->where('attribute_key', $v));
    }

    private function tab(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'review' => $query->whereIn('status', ['draft', 'changed']),
            'all' => $query,
            default => $query->where('status', $tab),
        };
    }

    /**
     * Each product's latest title and code (a product can be in several exports).
     *
     * @return Collection<int, CatalogItem>
     */
    private function products(Tenant $company, array $siteIds): Collection
    {
        if ($siteIds === []) {
            return collect();
        }

        $latest = CatalogItem::query()->selectRaw('max(id)')->where('tenant_id', $company->id)->whereIn('site_id', $siteIds)->groupBy('site_id');

        return CatalogItem::query()->where('tenant_id', $company->id)->whereIn('id', $latest)->get(['site_id', 'title', 'sku', 'url'])->keyBy('site_id');
    }
}
