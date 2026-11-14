{{-- Platform: one catalog export from a company's site, with every product it contained. Super Admin only. --}}
@extends('shell')

@section('title', $export->family_name.' · Export')

@section('content')
<a class="back-link" href="{{ route('platform.companies.site', $company) }}"><x-icon name="arrow-left" />Site connection</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $export->family_name }}</h1>
        <div class="cluster">
            @include('platform.site._state', ['export' => $export])
            <span class="muted">Export of {{ $export->created_at->format('j M Y, H:i') }} UTC</span>
        </div>
    </div>
</div>

@if ($export->status === 'failed')
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>This export did not finish.</strong> {{ $export->failed_reason }} Send the family again from the site.</span></p>
@elseif ($missing)
    <p class="alert alert-info"><x-icon name="info" /><span>Still waiting for {{ count($missing) === 1 ? 'chunk' : 'chunks' }} {{ implode(', ', array_slice($missing, 0, 20)) }}@if (count($missing) > 20) and {{ count($missing) - 20 }} more @endif.</span></p>
@endif

<section class="card" aria-labelledby="summary">
    <h2 id="summary" class="visually-hidden">Summary</h2>
    <dl class="details">
        <div><dt>Family on the site</dt><dd>{{ $export->family_slug }}@if ($export->family_site_id) · term {{ $export->family_site_id }}@endif</dd></div>
        <div><dt>Products</dt><dd>{{ number_format($export->items_received) }} of {{ number_format($export->items_expected) }}</dd></div>
        <div><dt>Chunks</dt><dd>{{ $export->chunks_received }} of {{ $export->chunks_expected }}</dd></div>
        <div><dt>Sent by</dt><dd>{{ $export->site_user ?? '—' }}</dd></div>
        <div><dt>From</dt><dd>{{ $export->site_url ?? '—' }}@if ($export->plugin_version) · connector {{ $export->plugin_version }}@endif</dd></div>
        <div><dt>Finished</dt><dd>{{ $export->completed_at ? $export->completed_at->format('j M Y, H:i').' UTC' : '—' }}</dd></div>
    </dl>
</section>

<section class="stack" aria-labelledby="products">
    <h2 id="products">Products</h2>
    @if ($items->isEmpty())
        <div class="card empty"><p class="muted">No products arrived in this export.</p></div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Product</th>
                        <th scope="col">Code</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="num">Site id</th>
                        <th scope="col">Changed on the site</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($items as $item)
                        <tr>
                            <td>{{ $item->title !== '' ? $item->title : '(no title)' }}</td>
                            <td class="nowrap">{{ $item->sku ?? '—' }}</td>
                            <td>{{ $item->status }}</td>
                            <td class="num">{{ $item->site_id }}</td>
                            <td class="nowrap">{{ $item->site_modified_at?->format('j M Y') ?? '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @include('pagination', ['paginator' => $items])
    @endif
</section>
@endsection
