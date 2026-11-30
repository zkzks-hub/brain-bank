{{-- Statements read from a family's sources and the quote check (S5 part 1, docs/KNOWLEDGE.md). On the platform (Super Admin) and on the knowledge desk (read only there without K1). --}}
@extends('shell')

@section('title', 'Statements · '.$family->name)

@section('content')
@php
    $filters = array_filter(['kind' => $kind, 'product' => $product]);
    $states = $summary['states'] ?? [];
    $productRow = $product ? ($products[$product] ?? null) : null;
@endphp
<a class="back-link" href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id]) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Statements</h1>
        <p class="muted measure">What the family's sources say about each product, read one source at a time. A statement is kept only when its quote is found word for word in the stored source and the quote holds its value; every other one is dropped, with the reason. Only the latest copy of each source counts.</p>
    </div>
</div>

@if (! $export)
    <div class="card empty"><p class="muted">No complete export of this family yet. Send it from the site first.</p></div>
@else
    <div class="stat-grid" role="group" aria-label="Reading of this family">
        <div class="card stat"><span class="stat-note">Sources read</span><span class="stat-value">{{ number_format(($states['done'] ?? 0) + ($states['skipped'] ?? 0)) }}</span><span class="stat-note">of {{ number_format($summary['sources']) }} stored</span></div>
        <div class="card stat"><span class="stat-note">Statements kept</span><span class="stat-value">{{ number_format($summary['verified']) }}</span><span class="stat-note">quote verified</span></div>
        <div class="card stat"><span class="stat-note">Dropped</span><span class="stat-value">{{ number_format($summary['dropped']) }}</span><span class="stat-note">{{ $summary['found'] ? round(100 * $summary['dropped'] / $summary['found']).'% of those found' : 'none yet' }}</span></div>
        {{-- The Super Admin sees the cost; the company's people its price (docs/BILLING.md). --}}
        <div class="card stat"><span class="stat-note">{{ auth()->user()->is_super_admin ? 'AI cost' : 'Usage' }}</span><span class="stat-value">${{ number_format(auth()->user()->is_super_admin ? $summary['cost'] : \App\Billing\Pricing::price($company, (float) $summary['cost']), 2) }}</span><span class="stat-note">for this family's readings</span></div>
    </div>

    @if ($attention->isNotEmpty())
        <section class="card stack" aria-labelledby="attention">
            <div class="card-head">
                <h2 id="attention">Sources not read</h2>
                <span class="muted">{{ ($states['waiting'] ?? 0) + ($states['failed'] ?? 0) + ($states['skipped'] ?? 0) }}</span>
            </div>
            @if ($states['waiting'] ?? 0)
                <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>Reading waits for AI.</strong> No model may take the task "Extract statements", or a monthly cap is reached. @if (auth()->user()->is_super_admin)Route the task under AI, Task routing, or raise the cap under AI, Caps, then press <strong>Read the sources</strong> on the family page.@else The Super Admin must route the task or raise the cap; then press <strong>Read the sources</strong> on the family page.@endif</span></p>
            @endif
            <ul class="list">
                @foreach ($attention as $reading)
                    @php($p = $products[$reading->site_id] ?? null)
                    <li class="row">
                        <div class="row-main">
                            <span class="row-title">{{ $p?->title ?: '#'.$reading->site_id }} · {{ \App\Models\CatalogSource::KINDS[$reading->source?->kind] ?? 'Source' }}</span>
                            <span class="row-meta">
                                @switch($reading->status)
                                    @case('waiting') <span class="chip chip-warning"><x-icon name="pause" />Waiting for AI</span> @break
                                    @case('skipped') <span class="chip"><x-icon name="skip" />Nothing to read</span> @break
                                    @default <span class="chip chip-danger"><x-icon name="alert-circle" />Failed</span>
                                @endswitch
                                {{ $reading->error }}
                                @if ($reading->source)
                                    · <a href="{{ \App\Knowledge\Screens::route('sources.show', $company, [$reading->catalog_source_id]) }}">Open the source</a>
                                @endif
                            </span>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif

    <section class="stack" aria-labelledby="list">
        <h2 id="list">{{ $result === 'dropped' ? 'Dropped statements' : 'Kept statements' }}</h2>
        <form class="card filters" method="get" action="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id]) }}" aria-label="Filter the statements">
            <input type="hidden" name="result" value="{{ $result }}">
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
            <div class="cluster">
                <button type="submit" class="btn btn-secondary">Show</button>
                @if ($filters || $reason)
                    <a class="btn btn-ghost" href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id, 'result' => $result]) }}">Clear</a>
                @endif
            </div>
        </form>
        @if ($product)
            <p class="muted">Only {{ $productRow?->title ?: '#'.$product }}{{ $productRow?->sku ? ' ('.$productRow->sku.')' : '' }}.</p>
        @endif

        <nav class="subnav subnav-wrap" aria-label="Show">
            <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id] + $filters) }}" @if ($result === 'verified') aria-current="page" @endif>Kept {{ number_format($counts['verified'] ?? 0) }}</a>
            <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id] + $filters + ['result' => 'dropped']) }}" @if ($result === 'dropped' && ! $reason) aria-current="page" @endif>Dropped {{ number_format($counts['dropped'] ?? 0) }}</a>
            @foreach ($reasons as $r => $n)
                <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id] + $filters + ['result' => 'dropped', 'reason' => $r]) }}" @if ($reason === $r) aria-current="page" @endif>{{ \App\Models\Statement::REASONS[$r] ?? $r }} {{ number_format($n) }}</a>
            @endforeach
        </nav>

        @if ($statements->isEmpty())
            <div class="card empty"><p class="muted">{{ ($counts['verified'] ?? 0) + ($counts['dropped'] ?? 0) ? 'No statement in this view.' : 'No statements yet. Press Read the sources on the family page; they appear here as each source is read.' }}</p></div>
        @else
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">Product</th>
                            <th scope="col">Statement</th>
                            <th scope="col">Quote</th>
                            <th scope="col">Source</th>
                            <th scope="col">Check</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($statements as $statement)
                            @php($p = $products[$statement->site_id] ?? null)
                            <tr>
                                <td>
                                    <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id, 'product' => $statement->site_id, 'result' => $result]) }}">{{ $p?->title ?: '#'.$statement->site_id }}</a>
                                    <span class="row-meta cell-sub">{{ $p?->sku ?? 'No code' }}</span>
                                </td>
                                <td>
                                    <span class="row-title">{{ $statement->attribute }}: {{ $statement->shown() }}</span>
                                    <span class="row-meta cell-sub">{{ \App\Models\Statement::KINDS[$statement->kind] ?? $statement->kind }}</span>
                                </td>
                                <td><q>{{ \Illuminate\Support\Str::limit($statement->quote, 300) }}</q></td>
                                <td class="nowrap">
                                    @if ($statement->source)
                                        <a href="{{ \App\Knowledge\Screens::route('sources.show', $company, [$statement->catalog_source_id]) }}">{{ \App\Http\Controllers\Platform\StatementController::where($statement) }}</a>
                                        <span class="row-meta cell-sub">{{ $statement->source->host }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if ($statement->result === 'verified')
                                        <span class="chip chip-success"><x-icon name="check-circle" />{{ $statement->match_kind === 'spacing' ? 'Found, spacing differs' : 'Found word for word' }}</span>
                                    @else
                                        <span class="chip chip-danger"><x-icon name="x" />{{ \App\Models\Statement::REASONS[$statement->reason] ?? 'Dropped' }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @include('pagination', ['paginator' => $statements])
        @endif
    </section>
@endif
@endsection
