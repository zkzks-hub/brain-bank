{{-- A company's sources, their snapshots and the allowed source list (system plan A9). On the platform (Super Admin) and on the knowledge desk; changing the list needs K1 ($canEdit). --}}
@extends('shell')

@section('title', 'Sources · '.$company->name)

@section('content')
@php
    $total = $counts->sum();
    $filters = array_filter(['family' => $family?->id, 'kind' => $kind, 'host' => $host]);
    $canEdit = auth()->user()->holds('K1', $company);
@endphp
<a class="back-link" href="{{ $family ? \App\Knowledge\Screens::route('families.show', $company, [$family->id]) : \App\Knowledge\Screens::route('families', $company) }}"><x-icon name="arrow-left" />{{ $family ? $family->name : 'Product families' }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Sources</h1>
        <p class="muted measure">Where each product's facts will be read from: its page on the site, its datasheets and its manufacturer's pages. Each one is stored with its date and a fingerprint (sha256); a new copy is kept only when the content changed. The site sends its own files; Brain Bank fetches outside pages only from the allowed list below.</p>
    </div>
</div>

<section class="card stack" aria-labelledby="allowed">
    <div class="card-head">
        <h2 id="allowed">Allowed sources</h2>
        <span class="muted">{{ $hosts->count() }} {{ $hosts->count() === 1 ? 'host' : 'hosts' }}</span>
    </div>
    <p class="muted measure">Manufacturer sites, standards bodies and the regulator only. A host also covers its subdomains. Nothing else on the web is fetched.</p>
    @if ($canEdit)
        <form class="inline-form" method="post" action="{{ \App\Knowledge\Screens::route('sources.allow', $company) }}">
            @csrf
            <x-field name="host" label="Host" required maxlength="191" inputmode="url" autocomplete="off" placeholder="impinj.com" />
            <button type="submit" class="btn btn-secondary"><x-icon name="plus" />Allow</button>
        </form>
    @else
        <p class="muted measure">Changing this list needs the switch "Edit facts and sources" (K1).</p>
    @endif
    @if ($hosts->isEmpty() && ! $canEdit)
        <p class="muted">No host is allowed yet.</p>
    @endif
    @if ($hosts->isNotEmpty())
        <ul class="list">
            @foreach ($hosts as $entry)
                <li class="row">
                    <div class="row-main">
                        <span class="row-title">{{ $entry->host }}</span>
                        <span class="row-meta">Added {{ $entry->created_at->format('j M Y') }} · <a href="{{ \App\Knowledge\Screens::route('sources', $company, ['host' => $entry->host]) }}">Its sources</a></span>
                    </div>
                    @if ($canEdit)
                        <form method="post" action="{{ \App\Knowledge\Screens::route('sources.disallow', $company, [$entry->id]) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-ghost" aria-label="Remove {{ $entry->host }}"><x-icon name="x" />Remove</button>
                        </form>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if ($blocked->isNotEmpty())
        <div class="stack-sm">
            <h3>Linked from products, not allowed</h3>
            <p class="muted measure">Hosts the product text links to. Allow one only if it is a primary source, such as the manufacturer.</p>
            <ul class="list">
                @foreach ($blocked as $blockedHost => $n)
                    <li class="row">
                        <div class="row-main">
                            <span class="row-title">{{ $blockedHost }}</span>
                            <span class="row-meta"><a href="{{ \App\Knowledge\Screens::route('sources', $company, ['host' => $blockedHost]) }}">{{ number_format($n) }} {{ $n === 1 ? 'link' : 'links' }}</a></span>
                        </div>
                        @if ($canEdit)
                            <form method="post" action="{{ \App\Knowledge\Screens::route('sources.allow', $company) }}">
                                @csrf
                                <input type="hidden" name="host" value="{{ $blockedHost }}">
                                <button type="submit" class="btn btn-sm btn-secondary" aria-label="Allow {{ $blockedHost }}"><x-icon name="plus" />Allow</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</section>

<section class="stack" aria-labelledby="list">
    <h2 id="list">Sources</h2>
    <form class="card filters" method="get" action="{{ \App\Knowledge\Screens::route('sources', $company) }}" aria-label="Filter the sources">
        <div class="field field-wide">
            <label class="label" for="f-family">Family</label>
            <select class="input" id="f-family" name="family">
                <option value="">Every family</option>
                @foreach ($families as $f)
                    <option value="{{ $f->id }}" @selected($family?->id === $f->id)>{{ $f->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-kind">Type</label>
            <select class="input" id="f-kind" name="kind">
                <option value="">Every type</option>
                @foreach (\App\Models\CatalogSource::KINDS as $k => $label)
                    <option value="{{ $k }}" @selected($kind === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @if ($host)
            <input type="hidden" name="host" value="{{ $host }}">
        @endif
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filters || $status)
                <a class="btn btn-ghost" href="{{ \App\Knowledge\Screens::route('sources', $company) }}">Clear</a>
            @endif
        </div>
    </form>
    @if ($host)
        <p class="muted">Only {{ $host }}.</p>
    @endif

    @if ($total > 0)
        <nav class="subnav subnav-wrap" aria-label="Show">
            <a href="{{ \App\Knowledge\Screens::route('sources', $company, $filters) }}" @if (! $status) aria-current="page" @endif>All {{ number_format($total) }}</a>
            @foreach (\App\Models\CatalogSource::STATUSES as $s => $label)
                @if ($counts[$s] ?? 0)
                    <a href="{{ \App\Knowledge\Screens::route('sources', $company, $filters + ['status' => $s]) }}" @if ($status === $s) aria-current="page" @endif>{{ $label }} {{ number_format($counts[$s]) }}</a>
                @endif
            @endforeach
        </nav>
    @endif

    @if ($sources->isEmpty())
        <div class="card empty"><p class="muted">{{ $total ? 'No source in this view.' : 'No sources yet. They are listed when a family arrives from the site.' }}</p></div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Product</th>
                        <th scope="col">Type</th>
                        <th scope="col">Address</th>
                        <th scope="col">State</th>
                        <th scope="col">Last copy</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($sources as $source)
                        @php($product = $products[$source->site_id] ?? null)
                        @php($snap = $source->latestSnapshot)
                        <tr>
                            <td>
                                <a href="{{ \App\Knowledge\Screens::route('sources.show', $company, [$source->id]) }}">{{ $product?->title ?: '#'.$source->site_id }}</a>
                                <span class="row-meta cell-sub">{{ $product?->sku ?? 'No code' }} · #{{ $source->site_id }}</span>
                            </td>
                            <td class="nowrap">{{ \App\Models\CatalogSource::KINDS[$source->kind] ?? $source->kind }}</td>
                            <td class="cell-url"><span class="row-title">{{ $source->host }}</span><span class="row-meta cell-sub">{{ \Illuminate\Support\Str::limit(parse_url($source->url, PHP_URL_PATH) ?: '/', 60) }}</span></td>
                            <td>@include('platform.sources._status', ['source' => $source])</td>
                            <td class="nowrap">
                                @if ($snap)
                                    {{ $snap->fetched_at->format('j M Y') }}
                                    <span class="row-meta cell-sub">{{ \Illuminate\Support\Number::fileSize($snap->bytes) }}@if ($source->snapshots > 1) · {{ $source->snapshots }} copies @endif</span>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('pagination', ['paginator' => $sources])
    @endif
</section>
@endsection
