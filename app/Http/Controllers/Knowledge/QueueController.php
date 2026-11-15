<?php

namespace App\Http\Controllers\Knowledge;

use App\Http\Controllers\Controller;
use App\Knowledge\FactDesk;
use App\Knowledge\Queue;
use App\Knowledge\Routing;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The review queue of the company (S6 part 3, system plan A10;
 * docs/KNOWLEDGE.md "Knowledge desk, part 3"): every waiting card across the
 * families, by family, topic and person, in queue order or oldest first, and
 * giving cards to one person or back to the topic's people.
 *
 * Who: the desk people see it (FactDesk::canSee); the Super Admin, the CEOs
 * and anyone with C4 give cards (Queue::canAssign). Everyone else gets
 * "not found".
 */
class QueueController extends Controller
{
    public const SHOW = ['waiting', 'changed'];

    public const GROUPS = ['person', 'family', 'topic'];

    public const ORDERS = ['queue', 'oldest'];

    public const PER_PAGE = 25;

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $reviewers = Queue::reviewers($company->id);
        $filter = $this->filter($request, $company, $reviewers);
        $families = CatalogFamily::query()->where('tenant_id', $company->id)->orderBy('name')->get(['id', 'name', 'current_export_id']);

        // The groups count every waiting card the filters show, whatever the person filter.
        $base = $this->query($company, $filter, $reviewers, withPerson: false);
        $listed = $this->query($company, $filter, $reviewers);
        $cards = (clone $listed)
            ->when($filter['order'] === 'oldest', fn ($q) => $q->orderBy('opened_at')->orderBy('id'), fn ($q) => $q->queued())
            ->cursorPaginate(self::PER_PAGE)->withQueryString();

        $facts = $cards->isEmpty() ? collect() : Fact::query()->where('tenant_id', $company->id)
            ->whereIn('id', $cards->pluck('fact_id')->filter()->unique())->get(['id', 'attribute', 'value', 'unit', 'own_value', 'own_unit', 'status'])->keyBy('id');

        return view('knowledge.queue.index', [
            'active' => 'queue',
            'company' => $company,
            'filter' => $filter,
            'reviewers' => $reviewers,
            'routing' => Routing::map($company->id),
            'families' => $families,
            'counts' => [
                'waiting' => $this->query($company, ['show' => 'waiting'] + $filter, $reviewers)->count(),
                'changed' => $this->query($company, ['show' => 'changed'] + $filter, $reviewers)->count(),
            ],
            'here' => $this->keep($filter),
            'groups' => $this->groups($filter['group'], $base, $reviewers, $families),
            'cards' => $cards,
            'facts' => $facts,
            'products' => $this->products($company, $cards->pluck('site_id')->filter()->unique()->all()),
            'names' => $this->names($cards->pluck('assignee_id')->merge($cards->pluck('assigned_by'))->filter()->unique()->values()->all()),
            'canAssign' => Queue::canAssign($request->user(), $company),
        ]);
    }

    /** Give the ticked cards, or every card the filters show, to one person or back to the topic's people. */
    public function assign(Request $request): RedirectResponse
    {
        $company = $this->desk($request);
        abort_unless(Queue::canAssign($request->user(), $company), 404);
        $data = $request->validate([
            'scope' => ['required', 'in:ticked,all'],
            'assignee' => ['required', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:'.Queue::NOTE_MAX],
            'ids' => ['array', 'max:'.Queue::PICK_MAX],
            'ids.*' => ['integer', 'min:1'],
        ], ['ids.max' => 'Tick at most '.Queue::PICK_MAX.' cards at a time.'], ['assignee' => 'person', 'note' => 'note']);
        $reviewers = Queue::reviewers($company->id);
        $filter = $this->filter($request, $company, $reviewers);
        $back = redirect()->route('knowledge.queue', $this->keep($filter));

        $to = $data['assignee'] === 'topic' ? null : (ctype_digit($data['assignee']) ? (int) $data['assignee'] : -1);
        if ($to === -1 || ($to !== null && ! $reviewers->has($to))) {
            return $back->withErrors(['assignee' => 'Pick someone of '.$company->name.' who may review cards, or give the cards back to the topic\'s people.'])->withInput();
        }
        if ($data['scope'] === 'ticked') {
            $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));
            if ($ids === []) {
                return $back->withErrors(['ids' => 'Tick at least one card, or give every card shown.'])->withInput();
            }
            $query = Card::query()->whereIn('id', $ids);
        } else {
            $query = $this->query($company, $filter, $reviewers);
        }

        $result = Queue::assign($company, $request->user(), $query, $to, $data['note'] ?? null, ['scope' => $data['scope']]);
        if ($result['given'] === 0) {
            return $back->with('status', $to === null ? 'Nothing changed: none of these cards was given to anyone.' : 'Nothing changed: none of these cards waits any more.');
        }
        $n = number_format($result['given']).' '.($result['given'] === 1 ? 'card' : 'cards');
        $message = ($to === null ? $n.' back with the people who hold '.($result['given'] === 1 ? 'its topic.' : 'their topics.') : $n.' given to '.$reviewers[$to]['name'].'.')
            .($result['more'] > 0 ? ' '.number_format($result['more']).' more: press again.' : '');

        return $back->with('status', $message);
    }

    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(FactDesk::canSee($request->user(), $company), 404);

        return $company;
    }

    /** @return array{show: string, family: ?int, topic: ?string, kind: ?string, person: int|string|null, group: ?string, order: string} */
    private function filter(Request $request, Tenant $company, Collection $reviewers): array
    {
        $family = ctype_digit((string) $request->input('family')) ? (int) $request->input('family') : null;
        if ($family && ! CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($family)->exists()) {
            $family = null;
        }
        $person = $request->input('person');
        $person = $person === 'none' ? 'none' : (ctype_digit((string) $person) && $reviewers->has((int) $person) ? (int) $person : null);

        return [
            'show' => in_array($request->input('show'), self::SHOW, true) ? $request->input('show') : 'waiting',
            'family' => $family,
            'topic' => in_array($request->input('topic'), Routing::topicKeys(), true) ? $request->input('topic') : null,
            'kind' => array_key_exists((string) $request->input('kind'), Card::KINDS) ? $request->input('kind') : null,
            'person' => $person,
            'group' => in_array($request->input('group'), self::GROUPS, true) ? $request->input('group') : 'person',
            'order' => in_array($request->input('order'), self::ORDERS, true) ? $request->input('order') : 'queue',
        ];
    }

    /** The filter for links and redirects, without the defaults. */
    private function keep(array $filter): array
    {
        return array_filter([
            'show' => $filter['show'] === 'waiting' ? null : $filter['show'],
            'family' => $filter['family'], 'topic' => $filter['topic'], 'kind' => $filter['kind'], 'person' => $filter['person'],
            'group' => $filter['group'] === 'person' ? null : $filter['group'],
            'order' => $filter['order'] === 'queue' ? null : $filter['order'],
        ], fn ($v) => $v !== null);
    }

    private function query(Tenant $company, array $filter, Collection $reviewers, bool $withPerson = true): Builder
    {
        $query = Card::query()->where('tenant_id', $company->id)
            ->when($filter['show'] === 'changed', fn ($q) => $q->where('status', 'changed'), fn ($q) => $q->waiting())
            ->when($filter['family'], fn ($q, $v) => $q->where('catalog_family_id', $v))
            ->when($filter['topic'], fn ($q, $v) => $q->where('topic', $v))
            ->when($filter['kind'], fn ($q, $v) => $q->where('kind', $v));
        if (! $withPerson || $filter['person'] === null) {
            return $query;
        }
        $holders = $reviewers->keys()->all();
        if ($filter['person'] === 'none') {
            return $query->where(fn ($q) => Routing::unheld($q, $holders));
        }

        return Routing::reaching($query, $filter['person'], $reviewers[$filter['person']]['topics'], $holders, Routing::soleHolders($company->id));
    }

    /**
     * The summary at the top: one row per person, family or topic, with the
     * cards waiting, the changed ones, and a link to the list.
     *
     * @return list<array{key: int|string, label: string, sub: ?string, waiting: int, changed: int, filter: array}>
     */
    private function groups(string $group, Builder $base, Collection $reviewers, Collection $families): array
    {
        if ($group === 'person') {
            $load = Queue::workload($base, $reviewers);
            $rows = [];
            foreach ($reviewers as $id => $r) {
                $l = $load['people'][$id];
                $rows[] = ['key' => $id, 'label' => $r['name'], 'sub' => trim(($r['department'] ?? 'No department').' · '.($r['topics'] ? implode(' ', $r['topics']) : 'no topic')),
                    'waiting' => $l['given'] + $l['topics'], 'changed' => $l['changed'], 'given' => $l['given'], 'filter' => ['person' => $id]];
            }
            if ($load['unheld'] > 0 || $reviewers->isEmpty()) {
                $rows[] = ['key' => 'none', 'label' => 'Not given to anyone', 'sub' => 'Reaches everyone who holds the topic', 'waiting' => $load['unheld'], 'changed' => null, 'given' => null, 'filter' => ['person' => 'none']];
            }

            return $rows;
        }

        $column = $group === 'family' ? 'catalog_family_id' : 'topic';
        $counts = (clone $base)->selectRaw("{$column} as g, count(*) as n, sum(case when status = 'changed' then 1 else 0 end) as c")->groupBy($column)->get();
        $topics = \App\Access\Permissions::GROUPS['topics'][2];
        $names = $families->pluck('name', 'id');

        return $counts->map(fn ($row) => [
            'key' => $row->g,
            'label' => $group === 'family' ? ($names[$row->g] ?? 'Family #'.$row->g) : $row->g,
            'sub' => $group === 'family' ? null : ($topics[$row->g] ?? null),
            'waiting' => (int) $row->n, 'changed' => (int) $row->c, 'given' => null,
            'filter' => [$group === 'family' ? 'family' : 'topic' => $row->g],
        ])->sortBy(fn ($r) => $group === 'family' ? mb_strtolower($r['label']) : $r['key'])->values()->all();
    }

    /** @return Collection<int, string> names by user id */
    private function names(array $ids): Collection
    {
        return $ids === [] ? collect() : User::query()->whereIn('id', $ids)->pluck('name', 'id');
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
