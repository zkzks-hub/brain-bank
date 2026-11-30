{{-- A family's review cards in queue order, where each topic's cards go, and the drafting of the family questions (S5 part 3, docs/KNOWLEDGE.md). On the platform (Super Admin) and on the knowledge desk; drafting and building need K1 ($canRun). --}}
@extends('shell')

@section('title', 'Review cards · '.$family->name)

@section('content')
@php
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $filters = array_filter(['topic' => $topic, 'kind' => $kind]);
    $tabs = ['waiting' => 'In the queue', 'changed' => 'Changed', 'done' => 'Reviewed', 'all' => 'All'];
    $tabCount = fn ($tab) => match ($tab) {
        'waiting' => ($counts['open'] ?? 0) + ($counts['changed'] ?? 0),
        'all' => $counts->sum(),
        default => $counts[$tab] ?? 0,
    };
    $busy = $draft?->busy();
    $plan = $draft?->plan ?? [];
    $canRun = auth()->user()->holds('K1', $company);
@endphp
<a class="back-link" href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id]) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Review cards</h1>
        <p class="muted measure">What people of {{ $company->name }} review for this family, in the order they get it: facts whose sources disagree first, then answers drafted to the family questions, then claims only the product page makes. Each card has a topic, and reaches the people who hold that topic.</p>
    </div>
    @if ($export && $canRun)
        <div class="page-head-actions">
            <form method="post" action="{{ \App\Knowledge\Screens::route('families.cards.build', $company, [$family->id]) }}">
                @csrf
                <button type="submit" class="btn btn-ghost"><x-icon name="undo" />Build the cards again</button>
            </form>
        </div>
    @endif
</div>

@unless ($canRun)
    <p class="muted measure">You can look at these cards. Drafting the answers and building the cards needs the switch "Edit facts and sources" (K1).</p>
@endunless
@if (! $export)
    <div class="card empty"><p class="muted">No complete export of this family yet. Send it from the site first.</p></div>
@else
    <div class="stat-grid" role="group" aria-label="Cards of this family">
        <div class="card stat"><span class="stat-note">In the queue</span><span class="stat-value">{{ number_format($summary['waiting']) }}</span><span class="stat-note">about {{ max(1, (int) ceil($summary['waiting'] * 45 / 60)) }} min of review</span></div>
        <div class="card stat"><span class="stat-note">Sources disagree</span><span class="stat-value">{{ number_format(($summary['lanes'][1] ?? 0) + ($summary['lanes'][2] ?? 0)) }}</span><span class="stat-note">first in the queue</span></div>
        <div class="card stat"><span class="stat-note">Drafted answers</span><span class="stat-value">{{ number_format($summary['lanes'][3] ?? 0) }}</span><span class="stat-note">each with its facts</span></div>
        <div class="card stat"><span class="stat-note">Claims of the product page</span><span class="stat-value">{{ number_format($summary['lanes'][4] ?? 0) }}</span><span class="stat-note">no datasheet backs them</span></div>
    </div>

    <section class="card stack" aria-labelledby="drafting">
        <div class="card-head">
            <h2 id="drafting">Family questions</h2>
            @if ($draft)
                <span class="chip {{ $draft->status === 'failed' ? 'chip-danger' : ($draft->status === 'waiting' ? 'chip-warning' : ($draft->status === 'done' ? 'chip-success' : '')) }}">{{ \App\Models\Draft::STATUSES[$draft->status] ?? $draft->status }}</span>
            @endif
        </div>
        <p class="muted measure">AI drafts two to four short answers to each of the {{ count(\App\Knowledge\Questions::ALL) }} questions below from this family's facts. An answer is kept only when it names the facts it rests on, every figure in it is in those facts, and each fact has a quote checked word for word in its source. Facts whose sources disagree are not used. Drafting runs only when you press the button: it uses AI.</p>
        @if ($draft)
            <p class="row-meta">
                {{ number_format($draft->questions_done) }} of {{ count($plan) }} questions drafted
                @if ($draft->found)
                    · {{ number_format($draft->kept) }} of {{ number_format($draft->found) }} answers kept
                @endif
                · {{ number_format($draft->facts) }} facts sent with each question · @if (auth()->user()->is_super_admin)AI cost ${{ number_format((float) $draft->cost, 2) }}@else usage ${{ number_format(\App\Billing\Pricing::price($company, (float) $draft->cost), 2) }}@endif
                @if ($draft->finished_at)
                    · finished {{ $draft->finished_at->format('j M Y, H:i') }} UTC
                @endif
            </p>
            @if ($draft->status === 'waiting')
                <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>Drafting waits for AI.</strong> {{ $draft->error }} @if (auth()->user()->is_super_admin)Route the task Draft selection knowledge to a model that may receive internal knowledge, allow it for this company, then press Draft the answers again.@else The Super Admin must route the task to a model that may receive internal knowledge; then press Go on drafting.@endif</span></p>
            @elseif ($draft->status === 'failed')
                <p class="alert alert-error"><x-icon name="alert-circle" /><span><strong>Drafting stopped.</strong> {{ $draft->error }} Press Draft the answers to go on from that question.</span></p>
            @elseif ($draft->error)
                <p class="alert alert-info" role="status"><x-icon name="clock" /><span>{{ $draft->error }} It is tried again{{ $draft->next_at ? ' at '.$draft->next_at->format('H:i').' UTC' : '' }}.</span></p>
            @endif
        @endif
        @if ($draftable === 0)
            <p class="muted">Nothing to draft from yet: the family has no facts that its sources agree on. Read the sources first (step 4 on the family page).</p>
        @endif
        @if ($canRun)
            <form method="post" action="{{ \App\Knowledge\Screens::route('families.cards.draft', $company, [$family->id]) }}">
                @csrf
                <button type="submit" class="btn {{ $draft ? 'btn-secondary' : 'btn-primary' }}" @disabled($busy || $draftable === 0)><x-icon name="draft" />{{ $draft && in_array($draft->status, ['failed', 'waiting'], true) ? 'Go on drafting' : ($draft ? 'Draft the answers again' : 'Draft the answers') }}</button>
            </form>
        @endif
        <details class="disclosure">
            <summary>The {{ count(\App\Knowledge\Questions::ALL) }} questions and who reviews their answers</summary>
            <ul class="list">
                @foreach (\App\Knowledge\Questions::ALL as $key => [$qTopic, $question, $hint])
                    @php $note = $draft?->notes[$key] ?? null; @endphp
                    <li class="stack-sm">
                        <div class="row">
                            <div class="row-main">
                                <span class="row-title">{{ $question }}</span>
                                <span class="row-meta">{{ $hint }}</span>
                            </div>
                            <span class="chip">{{ $qTopic }}</span>
                        </div>
                        @if ($note && $note['missing'])
                            <p class="row-meta"><strong>Missing to answer:</strong> {{ $note['missing'] }}</p>
                        @endif
                        @if ($note && $note['dropped'])
                            <ul class="defects">
                                @foreach ($note['dropped'] as $d)
                                    <li><span class="chip chip-warning">{{ \App\Models\Draft::REASONS[$d['reason']] ?? $d['reason'] }}</span> <span class="defect-detail">{{ $d['statement'] }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        </details>
    </section>

    <section class="card stack" aria-labelledby="routing">
        <h2 id="routing">Where cards go</h2>
        <p class="muted measure">A card reaches the people who may review cards and hold its topic. Topics come from the department (Site Engineer T1 T2 T3, Sales T4 T5 T6, Tech Support T3 T5 T7) and can be changed per person on People. When nobody holds a topic, its cards go to every reviewer and are marked outside department, so the queue never stops.</p>
        @if ($routing['reviewers'] === 0)
            <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>Nobody in {{ $company->name }} can review cards yet.</strong> Give someone the switch "Review cards in my topics" (R1) on People; the cards wait until then.</span></p>
        @endif
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">Topics, who gets their cards, and how many wait</caption>
                <thead><tr><th scope="col">Topic</th><th scope="col">Goes to</th><th scope="col" class="num">In the queue</th></tr></thead>
                <tbody>
                    @foreach ($routing['topics'] as $t => $route)
                        <tr>
                            <th scope="row"><span class="nowrap">{{ $t }}</span> <span class="row-meta cell-sub">{{ $topics[$t] }}</span></th>
                            <td>
                                @if ($route['nobody'])
                                    <span class="chip chip-warning"><x-icon name="alert-triangle" />Nobody yet</span>
                                @elseif ($route['outside'])
                                    <span class="chip chip-warning">Outside department</span>
                                    <span class="row-meta cell-sub">Nobody holds {{ $t }}: every reviewer ({{ $route['people'] }}) gets them.</span>
                                @else
                                    {{ $route['departments'] ? implode(', ', $route['departments']) : 'No department' }}
                                    <span class="row-meta cell-sub">{{ $route['people'] }} {{ $route['people'] === 1 ? 'person' : 'people' }}</span>
                                @endif
                            </td>
                            <td class="num">{{ number_format($summary['topics'][$t] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="stack" aria-labelledby="list">
        <h2 id="list">{{ $tabs[$show] }}</h2>
        <form class="card filters" method="get" action="{{ \App\Knowledge\Screens::route('families.cards', $company, [$family->id]) }}" aria-label="Filter the cards">
            <input type="hidden" name="show" value="{{ $show }}">
            <div class="field">
                <label class="label" for="f-topic">Topic</label>
                <select class="input" id="f-topic" name="topic">
                    <option value="">Every topic</option>
                    @foreach ($topics as $t => $label)
                        <option value="{{ $t }}" @selected($topic === $t)>{{ $t }} {{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="label" for="f-kind">Kind</label>
                <select class="input" id="f-kind" name="kind">
                    <option value="">Every kind</option>
                    @foreach (\App\Models\Card::KINDS as $k => $label)
                        <option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="cluster">
                <button type="submit" class="btn btn-secondary">Show</button>
                @if ($filters)
                    <a class="btn btn-ghost" href="{{ \App\Knowledge\Screens::route('families.cards', $company, [$family->id, 'show' => $show]) }}">Clear</a>
                @endif
            </div>
        </form>

        <nav class="subnav subnav-wrap" aria-label="Show">
            @foreach ($tabs as $tab => $label)
                <a href="{{ \App\Knowledge\Screens::route('families.cards', $company, [$family->id] + $filters + ['show' => $tab]) }}" @if ($show === $tab) aria-current="page" @endif>{{ $label }} {{ number_format($tabCount($tab)) }}</a>
            @endforeach
        </nav>

        @if ($cards->isEmpty())
            <div class="card empty"><p class="muted">{{ $counts->sum() ? 'No card in this view.' : 'No cards yet. Cards come from the facts after the cross-check (step 5 on the family page), and from the drafted answers above.' }}</p></div>
        @else
            <ol class="fact-list" role="list" aria-label="Cards in queue order">
                @foreach ($cards as $card)
                    @php
                        $route = $routing['topics'][$card->topic] ?? null;
                        $cardFacts = ($links[$card->id] ?? collect())->map(fn ($l) => $facts[$l->fact_id] ?? null)->filter();
                        $main = $card->fact_id ? ($facts[$card->fact_id] ?? null) : null;
                        $p = $card->site_id ? ($products[$card->site_id] ?? null) : null;
                    @endphp
                    <li class="card stack-sm">
                        <div class="card-head">
                            <div class="stack-sm">
                                @if ($card->isText())
                                    <span class="row-meta">{{ $card->question ? \App\Knowledge\Questions::text((string) $card->question) : 'About the family' }}</span>
                                    <span class="row-title">{{ $card->statement }}</span>
                                @else
                                    <span class="row-title">{{ $main ? $main->attribute.': '.$main->shown() : 'This fact is gone; the card leaves on the next build.' }}</span>
                                    <span class="row-meta">{{ $p?->title ?: '#'.$card->site_id }}{{ $p?->sku ? ' · '.$p->sku : '' }}</span>
                                @endif
                            </div>
                            <div class="cluster">
                                <span class="chip {{ $card->kind === 'conflict' ? 'chip-danger' : '' }}">{{ \App\Models\Card::KINDS[$card->kind] ?? $card->kind }}</span>
                                <span class="chip" title="{{ $topics[$card->topic] ?? '' }}">{{ $card->topic }}</span>
                            </div>
                        </div>
                        <p class="row-meta">
                            @if ($route && $route['nobody'])
                                Waits: nobody can review cards yet.
                            @elseif ($route && $route['outside'])
                                <strong>Outside department:</strong> nobody holds {{ $card->topic }}, so every reviewer gets it.
                            @elseif ($route)
                                Goes to {{ $route['departments'] ? implode(', ', $route['departments']) : 'the people who hold '.$card->topic }}.
                            @endif
                            @if ($card->lane === 1)
                                Sources of the same rank disagree: no source outranks the other.
                            @endif
                            @if ($card->status !== 'open')
                                <span class="chip {{ $card->status === 'changed' ? 'chip-warning' : '' }}">{{ \App\Models\Card::STATUSES[$card->status] ?? $card->status }}</span>
                            @endif
                            @if ($card->note)
                                {{ $card->note }}
                            @endif
                        </p>
                        @if ($cardFacts->isNotEmpty())
                            <div class="table-wrap">
                                <table class="table">
                                    <caption class="visually-hidden">What this card rests on</caption>
                                    <thead><tr><th scope="col">{{ $card->kind === 'draft' ? 'Fact' : 'Source' }}</th><th scope="col">Says</th><th scope="col">Quote</th></tr></thead>
                                    <tbody>
                                        @foreach ($cardFacts as $fact)
                                            @php
                                                $rows = ($factLinks[$fact->id] ?? collect());
                                                $rows = $card->kind === 'draft' ? $rows->where('agrees', true)->take(1) : $rows;
                                                $fp = $products[$fact->site_id] ?? null;
                                            @endphp
                                            @foreach ($rows as $link)
                                                @php
                                                    $statement = $statements[$link->statement_id] ?? null;
                                                    $source = $sources[$link->catalog_source_id] ?? null;
                                                @endphp
                                                <tr>
                                                    <td class="nowrap">
                                                        @if ($card->kind === 'draft')
                                                            {{ $fp?->sku ?: ($fp?->title ?: '#'.$fact->site_id) }}
                                                            <span class="row-meta cell-sub">{{ \App\Http\Controllers\Platform\FactController::where($source, $statement) }}</span>
                                                        @elseif ($source)
                                                            <a href="{{ \App\Knowledge\Screens::route('sources.show', $company, [$link->catalog_source_id]) }}">{{ \App\Http\Controllers\Platform\FactController::where($source, $statement) }}</a>
                                                            <span class="row-meta cell-sub">{{ $source->host }}</span>
                                                        @else
                                                            {{ \App\Models\CatalogSource::KINDS[$link->source_kind] ?? 'Source' }}
                                                        @endif
                                                    </td>
                                                    <td>{{ $statement ? $statement->attribute.': '.$statement->shown() : '' }}@if ($card->kind === 'conflict' && ! $link->agrees) <span class="chip chip-danger"><x-icon name="x" />Says something else</span>@endif</td>
                                                    <td>@if ($statement)<q>{{ \Illuminate\Support\Str::limit($statement->quote, 300) }}</q>@endif</td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ol>
            @include('pagination', ['paginator' => $cards])
        @endif
    </section>
@endif
@endsection
