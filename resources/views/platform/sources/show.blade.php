{{-- Platform: one source and every copy stored of it (system plan A9). Super Admin only. --}}
@extends('shell')

@section('title', (\App\Models\CatalogSource::KINDS[$source->kind] ?? 'Source').' · Sources')

@section('content')
<a class="back-link" href="{{ route('platform.companies.sources', $company) }}"><x-icon name="arrow-left" />Sources</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ \App\Models\CatalogSource::KINDS[$source->kind] ?? $source->kind }}</h1>
        <div class="cluster">
            @include('platform.sources._status', ['source' => $source])
            <span class="muted">{{ $product?->title ?: 'Product' }} · {{ $product?->sku ?? 'No code' }} · #{{ $source->site_id }}</span>
        </div>
    </div>
    @if ($source->origin === 'outside' && $allowed)
        <div class="page-head-actions">
            <form method="post" action="{{ route('platform.companies.sources.fetch', [$company, $source->id]) }}">
                @csrf
                <button type="submit" class="btn btn-secondary"><x-icon name="undo" />Fetch again</button>
            </form>
        </div>
    @endif
</div>

@if ($source->status === 'blocked')
    <p class="alert alert-info"><x-icon name="info" /><span>{{ $source->host }} is not on the allowed list, so nothing is fetched from it. Allow it on the Sources screen if it is a primary source.</span></p>
@elseif ($source->error)
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>{{ $source->status === 'failed' ? 'Gave up after '.$source->attempts.' tries.' : 'The last try did not work; it is tried again in a few minutes.' }}</strong> {{ $source->error }}</span></p>
@endif

<section class="card stack" aria-labelledby="about">
    <h2 id="about">Source</h2>
    <dl class="details">
        <div><dt>Address</dt><dd class="hash"><a href="{{ $source->url }}" rel="noopener noreferrer nofollow" target="_blank">{{ $source->url }}</a></dd></div>
        <div><dt>Comes from</dt><dd>{{ \App\Models\CatalogSource::ORIGINS[$source->origin] ?? $source->origin }}</dd></div>
        <div><dt>First seen</dt><dd>{{ $source->created_at->format('j M Y, H:i') }} UTC</dd></div>
        <div><dt>Content last confirmed</dt><dd>{{ $source->checked_at ? $source->checked_at->format('j M Y, H:i').' UTC' : 'Not yet' }}</dd></div>
    </dl>
    @if ($source->origin === 'site')
        <p class="muted measure">The site sends this file after each export of the family. To refresh it, send the family again from the connector on the site.</p>
    @endif
</section>

<section class="stack" aria-labelledby="copies">
    <h2 id="copies">Stored copies</h2>
    @if ($snapshots->isEmpty())
        <div class="card empty"><p class="muted">No copy yet. {{ $source->status === 'waiting' ? $source->waitingFor().'.' : '' }}</p></div>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Stored</th>
                        <th scope="col">Fingerprint (sha256)</th>
                        <th scope="col" class="num">Size</th>
                        <th scope="col">Type</th>
                        <th scope="col"><span class="visually-hidden">Download</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($snapshots as $snap)
                        <tr>
                            <td class="nowrap">{{ $snap->fetched_at->format('j M Y, H:i') }} UTC @if ($snap->id === $source->latest_snapshot_id)<span class="row-meta cell-sub">Current{{ $source->checked_at && $source->checked_at->gt($snap->fetched_at) ? ', unchanged on '.$source->checked_at->format('j M Y') : '' }}</span>@endif</td>
                            <td><span class="hash" title="{{ $snap->sha256 }}">{{ substr($snap->sha256, 0, 16) }}…</span>@if ($snap->final_url)<span class="row-meta cell-sub">Moved to {{ \Illuminate\Support\Str::limit($snap->final_url, 70) }}</span>@endif</td>
                            <td class="num">{{ \Illuminate\Support\Number::fileSize($snap->bytes) }}</td>
                            <td class="nowrap">{{ str_contains($snap->mime, 'pdf') ? 'PDF' : (str_contains($snap->mime, 'html') ? 'Web page' : 'Text') }}</td>
                            <td><a class="btn btn-sm btn-ghost" href="{{ route('platform.companies.sources.download', [$company, $source->id, $snap->id]) }}"><x-icon name="draft" />Download</a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection
