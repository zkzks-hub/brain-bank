{{-- Knowledge desk: gaps of the company's knowledge and where they came from (S6 part 3, plan A11; docs/KNOWLEDGE.md "Knowledge desk, part 3"). K1 ($canEdit) looks again, marks a gap as not a gap and opens it again. --}}
@extends('shell')

@section('title', 'Gaps')

@section('content')
@php
    $tabs = ['open' => 'Open', 'dismissed' => 'Not a gap', 'closed' => 'Closed'];
    $filters = array_filter(['family' => $filter['family'], 'kind' => $filter['kind']]);
    $familyNames = $families->pluck('name', 'id');
    $kindNotes = [
        'question' => 'a family question the facts cannot answer yet',
        'no_source' => 'no source says it any more',
        'no_datasheet' => 'no stored datasheet backs the specs',
        'test' => 'a colleague rated a test answer wrong or incomplete',
        'asked' => 'a colleague asked it in Ask and sent it to the open board',
    ];
    $canSeeTests = \App\Knowledge\Testing::canSee(auth()->user(), $company);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Gaps</h1>
        <p class="muted measure">What the knowledge of {{ $company->name }} does not cover yet, and where each gap came from. Gaps are found without AI each time a family's cards are built and each time a family question is drafted. A gap closes by itself when what was missing arrives.</p>
    </div>
    @if ($canEdit)
        <div class="page-head-actions">
            <form method="post" action="{{ route('knowledge.gaps.refresh') }}">
                @csrf
                <button type="submit" class="btn btn-ghost"><x-icon name="search" />Look again now</button>
            </form>
        </div>
    @endif
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif
@unless ($canEdit)
    <p class="muted measure">You can look at the gaps. Marking one as not a gap needs the switch "Edit facts and sources" (K1).</p>
@endunless

<div class="stat-grid" role="group" aria-label="Open gaps by kind">
    @foreach (\App\Models\Gap::KINDS as $kind => $label)
        <a class="card stat" href="{{ route('knowledge.gaps', array_filter(['kind' => $kind, 'family' => $filter['family']])) }}">
            <span class="stat-note">{{ $label }}</span>
            <span class="stat-value">{{ number_format($byKind[$kind] ?? 0) }}</span>
            <span class="stat-note">{{ $kindNotes[$kind] }}</span>
        </a>
    @endforeach
</div>

@if ($byFamily->isNotEmpty())
    <section class="stack" aria-labelledby="by-family">
        <h2 id="by-family">Open gaps by family</h2>
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">Open gaps of each family, by kind</caption>
                <thead>
                    <tr>
                        <th scope="col">Family</th>
                        <th scope="col" class="num">Questions</th>
                        <th scope="col" class="num">No source left</th>
                        <th scope="col" class="num">No datasheet</th>
                        <th scope="col" class="num">Test questions</th>
                        <th scope="col" class="num">Asked in Ask</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($byFamily->sortBy(fn ($row, $id) => mb_strtolower($familyNames[$id] ?? '')) as $id => $row)
                        <tr>
                            <th scope="row"><a href="{{ route('knowledge.gaps', ['family' => $id]) }}">{{ $familyNames[$id] ?? 'Family #'.$id }}</a></th>
                            <td class="num">{{ number_format($row['question'] ?? 0) }}</td>
                            <td class="num">{{ number_format($row['no_source'] ?? 0) }}</td>
                            <td class="num">{{ number_format($row['no_datasheet'] ?? 0) }}</td>
                            <td class="num">{{ number_format($row['test'] ?? 0) }}</td>
                            <td class="num">{{ number_format($row['asked'] ?? 0) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

<section class="stack" aria-labelledby="list">
    <h2 id="list">{{ $tabs[$filter['show']] }}</h2>
    <form class="card filters" method="get" action="{{ route('knowledge.gaps') }}" aria-label="Filter the gaps">
        @if ($filter['show'] !== 'open')
            <input type="hidden" name="show" value="{{ $filter['show'] }}">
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
                @foreach (\App\Models\Gap::KINDS as $k => $label)
                    <option value="{{ $k }}" @selected($filter['kind'] === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filters)
                <a class="btn btn-ghost" href="{{ route('knowledge.gaps', array_filter(['show' => $filter['show'] === 'open' ? null : $filter['show']])) }}">Clear</a>
            @endif
        </div>
    </form>

    <nav class="subnav subnav-wrap" aria-label="Show">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('knowledge.gaps', array_filter($filters + ['show' => $key === 'open' ? null : $key])) }}" @if ($filter['show'] === $key) aria-current="page" @endif>{{ $label }} {{ number_format($counts[$key] ?? 0) }}</a>
        @endforeach
    </nav>

    @if ($gaps->isEmpty())
        <div class="card empty"><p class="muted">
            @if ($counts->sum() === 0 && ! $filters)
                No gaps found yet. They are looked for each time a family's cards are built, after its sources are read and cross-checked.
            @else
                No gap in this view.
            @endif
        </p></div>
    @else
        <ul class="fact-list" aria-label="Gaps">
            @foreach ($gaps as $gap)
                @php
                    $p = $gap->site_id ? ($products[$gap->site_id] ?? null) : null;
                    $family = $familyNames[$gap->catalog_family_id] ?? 'Family #'.$gap->catalog_family_id;
                @endphp
                <li class="card stack-sm">
                    <div class="card-head">
                        <div class="stack-sm">
                            <span class="row-title">
                                @if ($gap->kind === 'question')
                                    {{ \App\Knowledge\Questions::text((string) $gap->question) }}
                                @elseif ($gap->kind === 'no_source')
                                    <a href="{{ route('knowledge.facts.show', $gap->fact_id) }}">{{ $gap->detail }}</a>
                                @elseif ($gap->kind === 'test')
                                    @if ($canSeeTests && $gap->test_case_id)
                                        <a href="{{ route('review.tests.show', $gap->test_case_id) }}">{{ $gap->detail }}</a>
                                    @else
                                        {{ $gap->detail }}
                                    @endif
                                @elseif ($gap->kind === 'asked')
                                    {{ $gap->detail }}
                                @else
                                    {{ $p?->title ?: '#'.$gap->site_id }}{{ $p?->sku ? ' ('.$p->sku.')' : '' }}
                                @endif
                            </span>
                            <span class="row-meta">
                                @if ($gap->kind === 'question')
                                    <strong>Missing:</strong> {{ $gap->detail }}
                                @elseif ($gap->kind === 'no_source')
                                    {{ $p?->title ?: '#'.$gap->site_id }}{{ $p?->sku ? ' ('.$p->sku.')' : '' }}
                                @elseif (in_array($gap->kind, ['test', 'asked'], true))
                                    {{ $gap->site_id ? ($p?->title ?: '#'.$gap->site_id).($p?->sku ? ' ('.$p->sku.')' : '') : 'The whole family' }}
                                @else
                                    {{ $gap->detail }}
                                @endif
                            </span>
                            <span class="row-meta">
                                <strong>Came from:</strong>
                                @if ($gap->kind === 'question')
                                    the drafted answers of <a href="{{ route('knowledge.families.cards', $gap->catalog_family_id) }}">{{ $family }}</a> (topic {{ \App\Knowledge\Questions::topic((string) $gap->question) }})
                                @elseif ($gap->kind === 'no_source')
                                    the cross-check of <a href="{{ route('knowledge.families.show', $gap->catalog_family_id) }}">{{ $family }}</a>
                                @elseif ($gap->kind === 'test')
                                    a test of the advisor on <a href="{{ route('knowledge.families.show', $gap->catalog_family_id) }}">{{ $family }}</a>
                                @elseif ($gap->kind === 'asked')
                                    a question asked in Ask about <a href="{{ route('knowledge.families.show', $gap->catalog_family_id) }}">{{ $family }}</a>
                                @else
                                    the sources of <a href="{{ route('knowledge.sources', ['family' => $gap->catalog_family_id, 'kind' => 'datasheet']) }}">{{ $family }}</a>
                                @endif
                                · found <time datetime="{{ $gap->found_at->toIso8601String() }}">{{ $gap->found_at->format('j M Y') }}</time>
                                @if ($gap->closed_at)
                                    · closed <time datetime="{{ $gap->closed_at->toIso8601String() }}">{{ $gap->closed_at->format('j M Y') }}</time>
                                @endif
                            </span>
                            @if ($gap->status === 'dismissed')
                                <span class="row-meta"><strong>Not a gap</strong>{{ $gap->dismisser ? ', said '.$gap->dismisser->name : '' }}{{ $gap->dismissed_at ? ' on '.$gap->dismissed_at->format('j M Y') : '' }}: <q>{{ $gap->reason }}</q></span>
                            @endif
                        </div>
                        <span class="chip {{ $gap->status === 'open' ? 'chip-warning' : ($gap->status === 'closed' ? 'chip-success' : '') }}">{{ \App\Models\Gap::KINDS[$gap->kind] ?? $gap->kind }}</span>
                    </div>
                    <p>@include('work._discussion-link', ['plain' => true, 'discussion' => ['type' => 'gap', 'id' => $gap->id, 'count' => $discussions[$gap->id] ?? 0]])</p>
                    @if ($canEdit && $gap->status === 'open')
                        <details class="disclosure">
                            <summary>Not a gap?</summary>
                            <form method="post" action="{{ route('knowledge.gaps.dismiss', $gap->id) }}" class="stack-sm">
                                @csrf
                                <div class="field">
                                    <label class="label" for="reason-{{ $gap->id }}">Why it is not a gap</label>
                                    <input class="input" id="reason-{{ $gap->id }}" name="reason" required maxlength="{{ \App\Models\Gap::REASON_MAX }}" autocomplete="off"
                                           placeholder="{{ $gap->kind === 'no_datasheet' ? 'The maker publishes no datasheet for it' : 'Not asked for this family' }}">
                                </div>
                                <div class="cluster"><button type="submit" class="btn btn-secondary btn-sm"><x-icon name="x" />Mark as not a gap</button></div>
                            </form>
                        </details>
                    @elseif ($canEdit && $gap->status === 'dismissed')
                        <form method="post" action="{{ route('knowledge.gaps.reopen', $gap->id) }}">
                            @csrf
                            <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="undo" />Open it again</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
        @include('pagination', ['paginator' => $gaps])
    @endif
</section>
@endsection
