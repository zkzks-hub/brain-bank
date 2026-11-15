{{--
    The public preview (S9 part 3, CEO desk, system plan 6.2; docs/DESK.md): what the public advisor may say,
    read from the public copy itself, by product; search, kind and family; one tap keeps a fact internal.
--}}
@extends('shell')

@section('title', 'Public preview')

@section('content')
@php
    $kinds = \App\Models\Statement::KINDS;
    $filters = array_filter(['q' => $filter['q'] !== '' ? $filter['q'] : null, 'kind' => $filter['kind'], 'family' => $filter['family']]);
    $keep = array_filter($filters + ['cursor' => request()->query('cursor')], fn ($v) => is_scalar($v) && $v !== '');
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
    $link = fn (?string $url) => is_string($url) && preg_match('#^https?://#i', $url) ? $url : null;
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Public preview</h1>
        <p class="muted measure">Everything the public advisor may say about the products of {{ $company->name }}: the public copy as the signed batches left it. <strong>Keep internal</strong> takes a fact out of it at once; showing it again needs a person who makes facts public and the next signed batch.</p>
    </div>
</div>

@include('publish._subnav', ['here' => 'preview'])

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

@if ($products === null)
    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The public database cannot be reached right now, so the public copy cannot be shown. Nothing is lost: try again in a moment.</span></p>
@else
    @if ($stats)
        <p class="muted">{{ $plural((int) $stats->facts, 'fact', 'facts') }} on {{ $plural((int) $stats->entities, 'product', 'products') }}, from batch {{ $stats->batch_number }} under version {{ $stats->policy_version }} of the policy. What goes out next is on <a href="{{ route('publish') }}">Publish</a>.</p>
    @endif

    <form class="card filters" method="get" action="{{ route('publish.preview') }}" role="search" aria-label="Search the public copy">
        <div class="field field-wide">
            <label class="label" for="p-q">Product, code, attribute or value</label>
            <input class="input" type="search" id="p-q" name="q" value="{{ $filter['q'] }}" maxlength="{{ \App\Publishing\Preview::MAX_QUERY }}">
        </div>
        <div class="field">
            <label class="label" for="p-kind">Kind</label>
            <select class="input" id="p-kind" name="kind">
                <option value="">Every kind</option>
                @foreach ($kinds as $key => $label)
                    <option value="{{ $key }}" @selected($filter['kind'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="p-family">Family</label>
            <select class="input" id="p-family" name="family">
                <option value="">Every family</option>
                @foreach ($families as $family)
                    <option value="{{ $family->id }}" @selected($filter['family'] === $family->id)>{{ $family->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="cluster">
            <button type="submit" class="btn btn-secondary"><x-icon name="search" />Search</button>
            @if ($filters)
                <a class="btn btn-ghost" href="{{ route('publish.preview') }}">Clear</a>
            @endif
        </div>
    </form>

    <section class="stack" aria-labelledby="results">
        <h2 id="results">{{ $filters ? 'Products that match' : 'Products' }}</h2>
        @if ($products->isEmpty())
            <div class="card empty">
                <p class="muted">
                    @if ($filters)
                        Nothing in the public copy matches. The advisor has nothing to say about it.
                    @elseif ($stats === false || ! $stats || (int) $stats->facts === 0)
                        Nothing is public yet. Facts reach the public copy when they are approved, made public and in a signed publish batch (see <a href="{{ route('publish') }}">Publish</a>).
                    @else
                        Nothing to show.
                    @endif
                </p>
            </div>
        @else
            <ul class="fact-list preview-mark" aria-label="Products in the public copy">
                @foreach ($products as $product)
                    @php
                        $rows = $facts->get((int) $product->site_id, collect());
                        $familyNames = json_decode((string) $product->families, true);
                        $familyNames = is_array($familyNames) ? array_filter($familyNames, 'is_string') : [];
                        $url = $link($product->url);
                        $head = 'product-'.$product->id;
                    @endphp
                    <li class="card stack" aria-labelledby="{{ $head }}">
                        <div class="card-head">
                            <div class="row-main">
                                <h3 id="{{ $head }}">{!! \App\Publishing\Preview::mark((string) $product->title, $filter['q']) !!}</h3>
                                <span class="row-meta">
                                    @if ($product->sku)Code {!! \App\Publishing\Preview::mark((string) $product->sku, $filter['q']) !!} · @endif{{ $plural((int) $product->facts, 'public fact', 'public facts') }}@if ($familyNames) · {{ implode(', ', $familyNames) }}@endif
                                </span>
                            </div>
                            @if ($url)
                                <a class="btn btn-ghost btn-sm" href="{{ $url }}" rel="noopener noreferrer">On the site<span class="visually-hidden">: {{ $product->title }}</span></a>
                            @endif
                        </div>
                        @if ($rows->isEmpty())
                            <p class="muted">No {{ $filter['kind'] ? mb_strtolower($kinds[$filter['kind']]) : '' }} fact of this product is public now.</p>
                        @else
                            <form method="post" action="{{ route('publish.preview.internal') }}">
                                @csrf
                                @foreach ($keep as $name => $value)
                                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                @endforeach
                                <ul class="list" aria-label="Public facts of {{ $product->title }}">
                                    @foreach ($rows as $row)
                                        <li class="row">
                                            <div class="row-main">
                                                <span><strong>{!! \App\Publishing\Preview::mark((string) $row->attribute, $filter['q']) !!}</strong>: {!! \App\Publishing\Preview::mark(\App\Models\Fact::join($row->value, $row->unit), $filter['q']) !!}</span>
                                                <span class="row-meta">{{ $kinds[$row->kind] ?? ucfirst((string) $row->kind) }} · batch {{ $row->batch_number }} · <a href="{{ route('knowledge.facts.show', $row->fact_id) }}">Fact page<span class="visually-hidden">: {{ $row->attribute }}</span></a></span>
                                            </div>
                                            <button type="submit" class="btn btn-secondary btn-sm" name="fact" value="{{ $row->fact_id }}" aria-label="Keep internal: {{ $row->attribute }} of {{ $product->title }}"><x-icon name="lock" />Keep internal</button>
                                        </li>
                                    @endforeach
                                </ul>
                            </form>
                            @if ($rows->count() < (int) $product->facts)
                                <p class="row-meta">
                                    @if ($filter['kind'])
                                        Showing its {{ mb_strtolower($kinds[$filter['kind']]) }} facts only.
                                    @else
                                        Showing the first {{ number_format($rows->count()) }}. Search for one of its facts to find the rest.
                                    @endif
                                </p>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
            @include('pagination', ['paginator' => $products])
        @endif
    </section>
@endif
@endsection
