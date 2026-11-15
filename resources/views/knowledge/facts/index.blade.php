{{-- Knowledge desk: the company's facts with their review state, filters, and the bulk approval of manufacturer specs (S6, plan A7; docs/KNOWLEDGE.md "Knowledge desk"). --}}
@extends('shell')

@section('title', 'Facts')

@section('content')
@php
    $filters = array_filter($filter);
    $tabs = [
        'review' => ['To review', ($counts['draft'] ?? 0) + ($counts['changed'] ?? 0)],
        'changed' => ['Changed since review', $counts['changed'] ?? 0],
        'approved' => ['Approved', $counts['approved'] ?? 0],
        'corrected' => ['Corrected', $counts['corrected'] ?? 0],
        'rejected' => ['Rejected', $counts['rejected'] ?? 0],
        'all' => ['All', $counts->sum()],
    ];
    $statusChips = ['draft' => '', 'approved' => 'chip-success', 'corrected' => 'chip-info', 'rejected' => 'chip-danger', 'changed' => 'chip-warning'];
    $agreementChips = ['conflict' => 'chip-danger', 'agree' => 'chip-success', 'single' => '', 'none' => 'chip-warning'];
    $productRow = $filter['product'] ? ($products[$filter['product']] ?? null) : null;
    $here = fn (array $extra = []) => route('knowledge.facts', $filters + $extra);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Facts</h1>
        <p class="muted measure">What the sources say about each product of {{ $company->name }}, and what your team decided. A fact is internal until someone makes it public. Open a fact to see its sources, its quotes and its full history.</p>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif
@if (session('bulk_batch') && $canBulk)
    <form class="cluster" method="post" action="{{ route('knowledge.facts.undo', session('bulk_batch')) }}">
        @csrf
        <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="undo" />Undo this bulk approval</button>
    </form>
@endif

@if ($canBulk && ! $bulk && $bulkCount > 0)
    <section class="card stack-sm" aria-labelledby="bulk-offer">
        <div class="card-head">
            <h2 id="bulk-offer">Manufacturer specs ready to approve</h2>
            <span class="chip chip-brass">{{ number_format($bulkCount) }}</span>
        </div>
        <p class="muted measure">Specifications that the datasheet or the manufacturer's page gives, where no source disagrees and nobody has decided yet. Look through them and approve them in one go. Conflicts and claims only your own page makes are never in this list.</p>
        <p><a class="btn btn-secondary" href="{{ $here(['view' => 'bulk']) }}"><x-icon name="check" />Review them for approval</a></p>
    </section>
@endif

<section class="stack" aria-labelledby="list">
    <h2 id="list">{{ $bulk ? 'Manufacturer specs ready to approve' : $tabs[$tab][0] }}</h2>
    <form class="card filters" method="get" action="{{ route('knowledge.facts') }}" aria-label="Filter the facts">
        @if ($bulk)
            <input type="hidden" name="view" value="bulk">
        @else
            <input type="hidden" name="show" value="{{ $tab }}">
        @endif
        <div class="field">
            <label class="label" for="f-family">Family</label>
            <select class="input" id="f-family" name="family">
                <option value="">Every family</option>
                @foreach ($families as $family)
                    <option value="{{ $family->id }}" @selected($filter['family'] === $family->id)>{{ $family->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-kind">Kind</label>
            <select class="input" id="f-kind" name="kind">
                <option value="">Every kind</option>
                @foreach (\App\Models\Statement::KINDS as $k => $label)
                    <option value="{{ $k }}" @selected($filter['kind'] === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @unless ($bulk)
            <div class="field">
                <label class="label" for="f-agreement">Sources</label>
                <select class="input" id="f-agreement" name="agreement">
                    <option value="">Any</option>
                    @foreach (\App\Models\Fact::AGREEMENTS as $k => $label)
                        <option value="{{ $k }}" @selected($filter['agreement'] === $k)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label class="label" for="f-visibility">Visibility</label>
                <select class="input" id="f-visibility" name="visibility">
                    <option value="">Any</option>
                    @foreach (\App\Models\Fact::VISIBILITIES as $k => $label)
                        <option value="{{ $k }}" @selected($filter['visibility'] === $k)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        @endunless
        <div class="field">
            <label class="label" for="f-name">Attribute</label>
            <input class="input" id="f-name" name="name" value="{{ $filter['name'] }}" maxlength="{{ \App\Knowledge\Attributes::MAX }}" placeholder="read range" autocomplete="off">
        </div>
        @if ($filter['product'])
            <input type="hidden" name="product" value="{{ $filter['product'] }}">
        @endif
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filters)
                <a class="btn btn-ghost" href="{{ route('knowledge.facts', $bulk ? ['view' => 'bulk'] : ['show' => $tab]) }}">Clear</a>
            @endif
        </div>
    </form>
    @if ($filter['product'])
        <p class="muted">Only {{ $productRow?->title ?: '#'.$filter['product'] }}{{ $productRow?->sku ? ' ('.$productRow->sku.')' : '' }}.</p>
    @endif

    @if ($bulk)
        <p><a class="back-link" href="{{ $here(['show' => 'review']) }}"><x-icon name="arrow-left" />Every fact</a></p>
    @else
        <nav class="subnav subnav-wrap" aria-label="Review state">
            @foreach ($tabs as $key => [$label, $n])
                <a href="{{ $here(['show' => $key]) }}" @if ($tab === $key) aria-current="page" @endif>{{ $label }} {{ number_format($n) }}</a>
            @endforeach
        </nav>
    @endif

    @if ($facts->isEmpty())
        <div class="card empty"><p class="muted">
            @if ($bulk)
                No manufacturer spec waits for a bulk approval{{ $filters ? ' with these filters' : '' }}.
            @elseif ($counts->sum() === 0)
                No facts yet. They are built from the sources of each product family, then wait here for your team.
            @else
                No fact in this view.
            @endif
        </p></div>
    @else
        @if ($bulk)
            <form method="post" action="{{ route('knowledge.facts.bulk') }}" class="stack" id="bulk-form">
                @csrf
                @foreach ($filters as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <div class="card cluster" role="group" aria-label="Approve">
                    <p class="muted">Tick the ones you checked, or approve all {{ number_format($bulkCount) }} that these filters show{{ $bulkCount > \App\Knowledge\FactDesk::BULK_MAX ? ' ('.number_format(\App\Knowledge\FactDesk::BULK_MAX).' at a time)' : '' }}. You can undo it afterwards.</p>
                    <button type="submit" name="scope" value="ticked" class="btn btn-secondary"><x-icon name="check" />Approve ticked</button>
                    <button type="submit" name="scope" value="all" class="btn"><x-icon name="check-circle" />Approve all {{ number_format(min($bulkCount, \App\Knowledge\FactDesk::BULK_MAX)) }}</button>
                </div>
        @endif
        <ul class="fact-list" aria-label="Facts">
            @foreach ($facts as $fact)
                @php $p = $products[$fact->site_id] ?? null; @endphp
                <li class="card stack-sm">
                    <div class="card-head">
                        <div class="cluster">
                            @if ($bulk)
                                <input class="pick" type="checkbox" name="ids[]" value="{{ $fact->id }}" id="pick-{{ $fact->id }}" aria-describedby="fact-{{ $fact->id }}">
                                <label class="visually-hidden" for="pick-{{ $fact->id }}">Tick {{ $fact->attribute }} of {{ $p?->title ?: '#'.$fact->site_id }}</label>
                            @endif
                            <div class="stack-sm" id="fact-{{ $fact->id }}">
                                <a class="row-title" href="{{ route('knowledge.facts.show', $fact->id) }}">{{ $fact->attribute }}: {{ $fact->current() }}</a>
                                <span class="row-meta">
                                    <a href="{{ $here(['product' => $fact->site_id] + ($bulk ? ['view' => 'bulk'] : ['show' => $tab])) }}">{{ $p?->title ?: '#'.$fact->site_id }}</a>{{ $p?->sku ? ' · '.$p->sku : '' }}
                                    · {{ \App\Models\Statement::KINDS[$fact->kind] ?? $fact->kind }}
                                    · {{ number_format($fact->sources) }} {{ $fact->sources === 1 ? 'source' : 'sources' }}, best: {{ \App\Models\CatalogSource::KINDS[array_search($fact->top_rank, \App\Models\CatalogSource::RANKS, true)] ?? 'none' }}
                                    @if ($fact->isCorrected())
                                        · The sources say {{ $fact->shown() }}
                                    @endif
                                </span>
                            </div>
                        </div>
                        <div class="cluster">
                            <span class="chip {{ $agreementChips[$fact->agreement] ?? '' }}">{{ \App\Models\Fact::AGREEMENTS[$fact->agreement] ?? $fact->agreement }}</span>
                            <span class="chip {{ $statusChips[$fact->status] ?? '' }}">{{ \App\Models\Fact::STATUSES[$fact->status] ?? $fact->status }}</span>
                            @if ($fact->visibility === 'public')
                                <span class="chip chip-brass"><x-icon name="users" />Public</span>
                            @endif
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($bulk)
            </form>
        @endif
        @include('pagination', ['paginator' => $facts])
    @endif
</section>
@endsection
