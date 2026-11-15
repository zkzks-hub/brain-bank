{{-- Platform: a family's facts after the cross-check, conflicts first, and the company's attribute names (S5 part 2, docs/KNOWLEDGE.md). Super Admin only. --}}
@extends('shell')

@section('title', 'Facts · '.$family->name)

@section('content')
@php
    $filters = array_filter(['kind' => $kind, 'product' => $product, 'name' => $name]);
    $agreements = $summary['agreements'] ?? [];
    $checks = $summary['checks'] ?? [];
    $productRow = $product ? ($products[$product] ?? null) : null;
    $tabs = ['conflict' => 'Sources disagree', 'agree' => 'Sources agree', 'single' => 'One source'] + (($counts['none'] ?? 0) ? ['none' => 'No source left'] : []);
    $chips = ['conflict' => ['chip-danger', 'alert-triangle'], 'agree' => ['chip-success', 'check-circle'], 'single' => ['', 'info'], 'none' => ['chip-warning', 'alert-circle']];
    // Decisions on a fact are made on the knowledge desk, inside the company (S6).
    $inCompany = \App\Tenancy\Workspace::current()?->tenant?->id === $company->id;
@endphp
<a class="back-link" href="{{ route('platform.companies.families.show', [$company, $family->id]) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Facts</h1>
        <p class="muted measure">What the sources say about each product, compared without AI. Names and units are made comparable (°F and °C, inches and millimetres, MHz and GHz), then each attribute is marked: one source, sources agree, or sources disagree. When they disagree, the fact shows the value of the source that ranks highest: the datasheet, then the manufacturer's page, then the product page.</p>
    </div>
    @if ($export)
        <form method="post" action="{{ route('platform.companies.families.facts.check', [$company, $family->id]) }}">
            @csrf
            <button type="submit" class="btn btn-secondary"><x-icon name="scale" />Check again</button>
        </form>
    @endif
</div>

@if (! $export)
    <div class="card empty"><p class="muted">No complete export of this family yet. Send it from the site first.</p></div>
@else
    <div class="stat-grid" role="group" aria-label="Cross-check of this family">
        <div class="card stat"><span class="stat-note">Facts</span><span class="stat-value">{{ number_format($summary['facts']) }}</span><span class="stat-note">on {{ number_format($summary['products']) }} {{ $summary['products'] === 1 ? 'product' : 'products' }}</span></div>
        <div class="card stat"><span class="stat-note">Sources disagree</span><span class="stat-value">{{ number_format($agreements['conflict'] ?? 0) }}</span><span class="stat-note">a person decides</span></div>
        <div class="card stat"><span class="stat-note">Sources agree</span><span class="stat-value">{{ number_format($agreements['agree'] ?? 0) }}</span><span class="stat-note">two or more sources</span></div>
        <div class="card stat"><span class="stat-note">One source</span><span class="stat-value">{{ number_format($agreements['single'] ?? 0) }}</span><span class="stat-note">nothing to compare with</span></div>
    </div>

    @if ($checks['due'] ?? 0)
        <p class="alert alert-info" role="status"><x-icon name="clock" /><span>{{ number_format($checks['due']) }} {{ $checks['due'] === 1 ? 'product is' : 'products are' }} being cross-checked. Reload the page in a minute.</span></p>
    @endif
    @if ($failed->isNotEmpty())
        <section class="card stack" aria-labelledby="failed">
            <div class="card-head">
                <h2 id="failed">Products not cross-checked</h2>
                <span class="muted">{{ number_format($checks['failed'] ?? 0) }}</span>
            </div>
            <p class="muted">Their facts are as they were before. Press <strong>Check again</strong> to try them again.</p>
            <ul class="list">
                @foreach ($failed as $row)
                    <li class="row"><div class="row-main"><span class="row-title">#{{ $row->site_id }}</span><span class="row-meta">{{ $row->error }}</span></div></li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="stack" aria-labelledby="list">
        <h2 id="list">{{ $show === 'all' ? 'Every fact' : ($tabs[$show] ?? 'Facts') }}</h2>
        @unless ($inCompany)
            <form class="cluster" method="post" action="{{ route('workspace.switch') }}">
                @csrf
                <input type="hidden" name="company" value="{{ $company->id }}">
                <input type="hidden" name="next" value="/knowledge/families/{{ $family->id }}">
                <span class="muted">Approving, correcting and rejecting facts happens on the knowledge desk, inside the company.</span>
                <button type="submit" class="btn btn-sm btn-secondary"><x-icon name="building" />Open {{ $company->name }}</button>
            </form>
        @endunless
        <form class="card filters" method="get" action="{{ route('platform.companies.families.facts', [$company, $family->id]) }}" aria-label="Filter the facts">
            <input type="hidden" name="show" value="{{ $show }}">
            <div class="field">
                <label class="label" for="f-kind">Kind</label>
                <select class="input" id="f-kind" name="kind">
                    <option value="">Every kind</option>
                    @foreach (\App\Models\Statement::KINDS as $k => $label)
                        <option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if ($product)
                <input type="hidden" name="product" value="{{ $product }}">
            @endif
            @if ($name)
                <input type="hidden" name="name" value="{{ $name }}">
            @endif
            <div class="cluster">
                <button type="submit" class="btn btn-secondary">Show</button>
                @if ($filters)
                    <a class="btn btn-ghost" href="{{ route('platform.companies.families.facts', [$company, $family->id, 'show' => $show]) }}">Clear</a>
                @endif
            </div>
        </form>
        @if ($product || $name)
            <p class="muted">Only {{ $product ? ($productRow?->title ?: '#'.$product).($productRow?->sku ? ' ('.$productRow->sku.')' : '') : '' }}{{ $product && $name ? ', ' : '' }}{{ $name ? 'the attribute "'.$name.'"' : '' }}.</p>
        @endif

        <nav class="subnav subnav-wrap" aria-label="Show">
            @foreach ($tabs as $tab => $label)
                <a href="{{ route('platform.companies.families.facts', [$company, $family->id] + $filters + ['show' => $tab]) }}" @if ($show === $tab) aria-current="page" @endif>{{ $label }} {{ number_format($counts[$tab] ?? 0) }}</a>
            @endforeach
            <a href="{{ route('platform.companies.families.facts', [$company, $family->id] + $filters + ['show' => 'all']) }}" @if ($show === 'all') aria-current="page" @endif>All {{ number_format($counts->sum()) }}</a>
        </nav>

        @if ($facts->isEmpty())
            <div class="card empty"><p class="muted">{{ $counts->sum() ? 'No fact in this view.' : 'No facts yet. Facts are built from the kept statements as each source is read (step 4 on the family page).' }}</p></div>
        @else
            <ul class="fact-list" aria-label="Facts">
                @foreach ($facts as $fact)
                    @php
                        $p = $products[$fact->site_id] ?? null;
                        [$chipClass, $chipIcon] = $chips[$fact->agreement] ?? ['', 'info'];
                        $rows = $links[$fact->id] ?? collect();
                    @endphp
                    <li class="card stack-sm">
                        <div class="card-head">
                            <div class="stack-sm">
                                @if ($inCompany)
                                    <a class="row-title" href="{{ route('knowledge.facts.show', $fact->id) }}">{{ $fact->attribute }}: {{ $fact->shown() }}</a>
                                @else
                                    <span class="row-title">{{ $fact->attribute }}: {{ $fact->shown() }}</span>
                                @endif
                                <span class="row-meta">
                                    <a href="{{ route('platform.companies.families.facts', [$company, $family->id, 'product' => $fact->site_id, 'show' => $show]) }}">{{ $p?->title ?: '#'.$fact->site_id }}</a>{{ $p?->sku ? ' · '.$p->sku : '' }}
                                    · {{ \App\Models\Statement::KINDS[$fact->kind] ?? $fact->kind }}
                                    @if ($fact->compared)
                                        · Compared as {{ implode('; ', $fact->compared) }}
                                    @endif
                                </span>
                            </div>
                            <span class="chip {{ $chipClass }}"><x-icon :name="$chipIcon" />{{ \App\Models\Fact::AGREEMENTS[$fact->agreement] ?? $fact->agreement }}</span>
                        </div>
                        @if ($fact->agreement === 'conflict')
                            <p class="row-meta">
                                @if ($fact->basis === 'tie')
                                    <strong>No source outranks the other:</strong> sources of the same kind disagree. The value shown is what most of them say; a person must decide.
                                @else
                                    <strong>Shown:</strong> the value of the {{ mb_strtolower(\App\Models\CatalogSource::KINDS[array_search($fact->top_rank, \App\Models\CatalogSource::RANKS, true)] ?? 'best source') }}, which outranks the others.
                                @endif
                            </p>
                        @endif
                        @if ($rows->isNotEmpty())
                            <div class="table-wrap">
                                <table class="table">
                                    <caption class="visually-hidden">Sources of {{ $fact->attribute }} for {{ $p?->title ?: '#'.$fact->site_id }}</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">Source</th>
                                            <th scope="col">Says</th>
                                            <th scope="col">Quote</th>
                                            <th scope="col">Same as the fact</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($rows as $link)
                                            @php
                                                $statement = $statements[$link->statement_id] ?? null;
                                                $source = $sources[$link->catalog_source_id] ?? null;
                                            @endphp
                                            <tr>
                                                <td class="nowrap">
                                                    @if ($source)
                                                        <a href="{{ route('platform.companies.sources.show', [$company, $link->catalog_source_id]) }}">{{ \App\Http\Controllers\Platform\FactController::where($source, $statement) }}</a>
                                                        <span class="row-meta cell-sub">{{ $source->host }}</span>
                                                    @else
                                                        {{ \App\Models\CatalogSource::KINDS[$link->source_kind] ?? 'Source' }}
                                                    @endif
                                                </td>
                                                <td>{{ $statement ? $statement->attribute.': '.$statement->shown() : '' }}</td>
                                                <td>
                                                    @if ($statement)
                                                        <q>{{ \Illuminate\Support\Str::limit($statement->quote, 300) }}</q>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if ($link->agrees)
                                                        <span class="chip chip-success"><x-icon name="check" />Yes</span>
                                                    @else
                                                        <span class="chip chip-danger"><x-icon name="x" />Says something else</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @elseif ($fact->agreement === 'none')
                            <p class="muted">No statement of the latest sources says this any more. It was reviewed, so it is kept for a person to decide.</p>
                        @endif
                    </li>
                @endforeach
            </ul>
            @include('pagination', ['paginator' => $facts])
        @endif
    </section>

    <section class="card stack" aria-labelledby="names">
        <div class="card-head">
            <h2 id="names">Names read as the same</h2>
            <span class="muted">{{ $synonyms->count() }} of {{ \App\Models\AttributeSynonym::LIMIT }}</span>
        </div>
        <p class="muted measure">Sources name the same thing differently. Brain Bank already reads common names as one (operating temperature, read range, frequency, IP rating, dimensions, weight, chip, memory, protocol, mounting). Add the company's own names here; they count for every family of the company, and its facts are built again.</p>
        <form class="inline-form" method="post" action="{{ route('platform.companies.attribute-names.store', $company) }}">
            @csrf
            <input type="hidden" name="family" value="{{ $family->id }}">
            <x-field name="alias" label="Name as the sources write it" required maxlength="120" autocomplete="off" placeholder="Max. tag read" list="attribute-names" />
            <x-field name="target" label="Same as" required maxlength="120" autocomplete="off" placeholder="Read range" list="attribute-names" />
            <button type="submit" class="btn btn-secondary"><x-icon name="plus" />Add</button>
        </form>
        <datalist id="attribute-names">
            @foreach ($names as $row)
                <option value="{{ $row->attribute_key }}"></option>
            @endforeach
        </datalist>
        @if ($synonyms->isNotEmpty())
            <ul class="list">
                @foreach ($synonyms as $synonym)
                    <li class="row">
                        <div class="row-main">
                            <span class="row-title">{{ $synonym->alias }} <span class="muted">is read as</span> {{ $synonym->target }}</span>
                            <span class="row-meta">Added {{ $synonym->created_at->format('j M Y') }}</span>
                        </div>
                        <form method="post" action="{{ route('platform.companies.attribute-names.destroy', [$company, $synonym->id]) }}">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="family" value="{{ $family->id }}">
                            <button type="submit" class="btn btn-sm btn-ghost" aria-label="Remove {{ $synonym->alias }}"><x-icon name="x" />Remove</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($names->isNotEmpty())
            <details class="disclosure">
                <summary>Specification names in this family ({{ number_format($names->count()) }})</summary>
                <p class="muted">As Brain Bank groups them. A name with only one-source facts may be another name for one above it.</p>
                <ul class="list">
                    @foreach ($names as $row)
                        <li class="row">
                            <div class="row-main">
                                <a class="row-title" href="{{ route('platform.companies.families.facts', [$company, $family->id, 'name' => $row->attribute_key, 'show' => 'all']) }}">{{ $row->attribute_key }}</a>
                                <span class="row-meta">{{ number_format($row->n) }} {{ (int) $row->n === 1 ? 'fact' : 'facts' }}{{ (int) $row->singles ? ', '.number_format($row->singles).' from one source' : '' }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>
@endif
@endsection
