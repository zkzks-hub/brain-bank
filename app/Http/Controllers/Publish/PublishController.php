<?php

namespace App\Http\Controllers\Publish;

use App\Http\Controllers\Controller;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\PublishBatch;
use App\Models\PublishItem;
use App\Models\PublishPolicy;
use App\Models\PublishWithdrawal;
use App\Models\Tenant;
use App\Publishing\Batches;
use App\Publishing\Policy;
use App\Publishing\PublicCopy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Publishing inside the current company (S9 part 1, system plan A12 and the
 * CEO's sign-off; docs/PUBLISHING.md): the policy table and its versions,
 * the publish batches with what each adds, changes and removes, and the
 * facts withdrawn from the public copy.
 *
 * Who: the Super Admin, CEOs, and anyone with K3, K4 or K5 see it (everyone
 * else gets "not found"); K4 prepares, a company member with K5 signs (with
 * their password), K4 or K5 rolls back.
 */
class PublishController extends Controller
{
    public const HISTORY = 20;

    public const PER_PAGE = 100;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $user = $request->user();

        return view('publish.index', [
            'active' => 'publish',
            'company' => $company,
            'policy' => Policy::current($company),
            'proposal' => Policy::proposal($company),
            'open' => Batches::open($company),
            'batches' => PublishBatch::query()->where('tenant_id', $company->id)->with(['preparer:id,name,is_super_admin', 'signer:id,name'])
                ->orderByDesc('id')->cursorPaginate(self::HISTORY)->withQueryString(),
            // The public database may be out of reach: the page still opens and says so.
            'stats' => rescue(fn () => PublicCopy::stats($company->id) ?? false, null),
            'waiting' => $this->waiting($company),
            'withdrawals' => PublishWithdrawal::query()->where('tenant_id', $company->id)->where('created_at', '>=', now()->subDays(7))
                ->orderByDesc('id')->limit(10)->get(),
            'withdrawnWeek' => PublishWithdrawal::query()->where('tenant_id', $company->id)->where('created_at', '>=', now()->subDays(7))->count(),
            'products' => $this->products($company, PublishWithdrawal::query()->where('tenant_id', $company->id)
                ->where('created_at', '>=', now()->subDays(7))->orderByDesc('id')->limit(10)->pluck('site_id')->all()),
            'canPrepare' => Batches::canPrepare($user, $company),
            'canSign' => Batches::canSign($user, $company),
            'canPropose' => Policy::canPropose($user, $company),
        ]);
    }

    public function policy(Request $request): View
    {
        $company = $this->desk($request);
        $user = $request->user();
        $current = Policy::current($company);
        $proposal = Policy::proposal($company);

        $versions = PublishPolicy::query()->where('tenant_id', $company->id)->whereIn('status', ['signed', 'replaced'])
            ->orderByDesc('version')->limit(20)->get();

        return view('publish.policy', [
            'active' => 'publish',
            'company' => $company,
            'policy' => $current,
            'proposal' => $proposal,
            'form' => old('rules', $proposal?->rules ?? $current?->rules ?? Policy::DEFAULTS),
            'versions' => $versions,
            'people' => $this->people([...$versions->pluck('signed_by')->all(), $proposal?->proposed_by]),
            'canPropose' => Policy::canPropose($user, $company),
            'canSign' => Batches::canSign($user, $company),
        ]);
    }

    public function propose(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Policy::canPropose($request->user(), $company), 404);
        $data = $request->validate(['rules' => ['required', 'array']], ['rules.required' => 'Choose a rule for every kind of fact.']);
        Policy::propose($company, $request->user(), $data['rules']);

        return redirect()->route('publish.policy')->with('status', Batches::canSign($request->user(), $company)
            ? 'The proposal is saved. Sign it below to make it the policy.'
            : 'The proposal is saved. The people who sign publish batches are told it waits for their signature.');
    }

    public function signPolicy(Request $request, int $policy): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canSign($request->user(), $company), 404);
        $this->password($request);
        $signed = Policy::sign($company, $request->user(), $policy);

        return redirect()->route('publish.policy')->with('status', "Version {$signed->version} of the policy is signed. Facts of kinds it keeps internal leave the public copy now.");
    }

    public function discardPolicy(Request $request, int $policy): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Policy::canPropose($request->user(), $company), 404);
        Policy::discard($company, $request->user(), $policy);

        return redirect()->route('publish.policy')->with('status', 'The proposal is discarded. The signed policy stays as it is.');
    }

    public function prepare(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canPrepare($request->user(), $company), 404);
        $batch = Batches::prepare($company, $request->user());

        return redirect()->route('publish.batch', $batch->id)->with('status', "Batch {$batch->number} is ready. A person who signs publish batches is told it waits for their signature.");
    }

    public function show(Request $request, int $batch): View
    {
        $company = $this->desk($request);
        $user = $request->user();
        $batch = PublishBatch::query()->where('tenant_id', $company->id)->with(['policy', 'preparer:id,name,is_super_admin', 'signer:id,name', 'roller:id,name,is_super_admin'])
            ->findOrFail($batch);
        $show = in_array($request->query('show'), array_keys(PublishItem::ACTIONS), true) ? $request->query('show') : null;
        $items = PublishItem::query()->where('tenant_id', $company->id)->where('publish_batch_id', $batch->id)
            ->when($show, fn ($q, $action) => $q->where('action', $action))
            ->orderBy('id')->cursorPaginate(self::PER_PAGE)->withQueryString();

        return view('publish.batch', [
            'active' => 'publish',
            'company' => $company,
            'batch' => $batch,
            'show' => $show,
            'items' => $items,
            'products' => $this->products($company, $items->pluck('site_id')->unique()->all()),
            'facts' => Fact::query()->where('tenant_id', $company->id)->whereIn('id', $items->pluck('fact_id'))->pluck('id')->flip(),
            'latest' => Batches::latestPublished($company->id)?->id === $batch->id,
            'canPrepare' => Batches::canPrepare($user, $company),
            'canSign' => Batches::canSign($user, $company) && (int) $batch->prepared_by !== $user->id,
            'ownBatch' => (int) $batch->prepared_by === $user->id,
            'canRollBack' => Batches::canRollBack($user, $company),
            'canEnd' => Batches::canPrepare($user, $company) || Batches::canSign($user, $company),
        ]);
    }

    public function sign(Request $request, int $batch): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canSign($request->user(), $company), 404);
        $this->password($request);
        $signed = Batches::sign($company, $request->user(), $batch);

        return redirect()->route('publish.batch', $signed->id)->with('status', "Batch {$signed->number} is signed. It is published in the background within a few minutes.");
    }

    public function discard(Request $request, int $batch): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canPrepare($request->user(), $company) || Batches::canSign($request->user(), $company), 404);
        Batches::discard($company, $request->user(), $batch);

        return redirect()->route('publish')->with('status', 'The batch is discarded. Nothing was published.');
    }

    public function retry(Request $request, int $batch): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canPrepare($request->user(), $company) || Batches::canSign($request->user(), $company), 404);
        Batches::retry($company, $request->user(), $batch);

        return redirect()->route('publish.batch', $batch)->with('status', 'Publishing is tried again in the background.');
    }

    public function rollBack(Request $request, int $batch): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Batches::canRollBack($request->user(), $company), 404);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:'.Batches::REASON_MAX]]);
        Batches::rollBack($company, $request->user(), $batch, $data['reason'] ?? null);

        return redirect()->route('publish.batch', $batch)->with('status', 'The roll back runs in the background within a few minutes.');
    }

    /** The company of the request, when this person may open publishing; else "not found". */
    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(Batches::canSee($request->user(), $company), 404);

        return $company;
    }

    /** Signing asks for the signer's own password again. */
    private function password(Request $request): void
    {
        $request->validate(['password' => ['required', 'string', 'current_password']], [
            'password.required' => 'Type your password to sign.',
            'password.current_password' => 'That is not your password.',
        ]);
    }

    /** Approved public facts not in the public copy yet (a count, without reading the public database). */
    private function waiting(Tenant $company): array
    {
        $kinds = Policy::publicKinds($company);

        return [
            'public' => Fact::query()->where('tenant_id', $company->id)->where('visibility', 'public')->count(),
            'eligible' => $kinds === [] ? 0 : PublicCopy::eligible($company->id, $kinds)->count(),
            'internalSettled' => $kinds === [] ? 0 : Fact::query()->where('tenant_id', $company->id)->whereIn('status', Fact::SETTLED)
                ->where('visibility', 'internal')->whereNull('held_internal_at')->whereIn('kind', $kinds)->count(),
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

    /** @return Collection<int, string> user id => name */
    private function people(array $ids): Collection
    {
        $ids = array_values(array_filter($ids));

        return $ids === [] ? collect() : \App\Models\User::query()->whereIn('id', $ids)->pluck('name', 'id');
    }
}
