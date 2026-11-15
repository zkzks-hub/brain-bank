{{-- Site sync (S9 part 2, plan A13; docs/SITE-SYNC.md): what the company's site shows, the change batch waiting for it, batches applied and undone there, and the latest exports. --}}
@extends('shell')

@section('title', 'Site sync')

@section('content')
@php
    $stopped = fn ($at) => $at && $at->lt(now()->subHours(\App\Publishing\SiteSync::STOPPED_HOURS));
    $when = fn ($at) => $at ? $at->format('j M Y, H:i').' UTC' : '';
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Site sync</h1>
        <p class="muted measure">The public facts of {{ $company->name }} on its own website. Brain Bank never changes the site: the site's connector plugin fetches each change batch, and a person on the site applies it and can undo it.</p>
    </div>
    @if ($canPrepare && $connector && ! $working)
        <div class="page-head-actions">
            <form method="post" action="{{ route('site-sync.full') }}">
                @csrf
                <button type="submit" class="btn btn-secondary" aria-describedby="full-help"><x-icon name="sync" />Prepare a full batch</button>
            </form>
        </div>
    @endif
</div>

@if (session('status'))
    <div class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></div>
@endif
@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

@if (! $connector)
    <div class="card empty stack-sm">
        <p class="muted">The company has no site connection yet. The Super Admin makes one under Platform, Companies, the company, Site connection. Change batches start when the site is connected and the public copy holds facts.</p>
    </div>
@else
    <section class="tiles tiles-4" aria-label="The site">
        <div class="tile">
            <span class="tile-label"><x-icon name="globe" />On the site</span>
            <span class="stat-value">{{ number_format($shown['facts']) }}</span>
            <span class="row-meta">public {{ \Illuminate\Support\Str::plural('fact', $shown['facts']) }} on {{ number_format($shown['products']) }} {{ \Illuminate\Support\Str::plural('product', $shown['products']) }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="check-circle" />In the public copy</span>
            <span class="stat-value">{{ $stats ? number_format($stats->facts) : '0' }}</span>
            <span class="row-meta">{{ \Illuminate\Support\Str::plural('fact', $stats ? (int) $stats->facts : 0) }} on {{ $stats ? number_format($stats->entities) : '0' }} {{ \Illuminate\Support\Str::plural('product', $stats ? (int) $stats->entities : 0) }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="clock" />Waiting for the site</span>
            <span class="stat-value">{{ $ready ? number_format($ready->products()) : '0' }}</span>
            <span class="row-meta">{{ \Illuminate\Support\Str::plural('product', $ready ? $ready->products() : 0) }} to update or clear</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="plug" />Site connection</span>
            <span class="stat-value">{{ $connector->active ? 'On' : 'Off' }}</span>
            <span class="row-meta">@if ($connector->last_contact_at)last request <time datetime="{{ $connector->last_contact_at->toIso8601String() }}">{{ $connector->last_contact_at->diffForHumans() }}</time>@else no request yet @endif</span>
        </div>
    </section>
    @if ($stats === null)
        <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The public database cannot be reached right now, so its numbers are missing. Change batches wait until it is back.</span></p>
    @endif
    @if (! $connector->active)
        <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The site connection is switched off, so the site cannot fetch change batches. The Super Admin switches it on under Site connection.</span></p>
    @endif

    <div class="person-grid">
        <section class="card stack" aria-labelledby="next">
            <h2 id="next">Next change batch</h2>
            @if ($working)
                <div class="card-head">
                    <span class="row-title"><a href="{{ route('site-sync.batch', $working->id) }}">Change batch {{ $working->number }}</a></span>
                    @include('site-sync._chip', ['batch' => $working])
                </div>
                @php $since = $working->status === 'applying' ? $working->started_at : $working->undo_started_at; @endphp
                <p class="row-meta">Started on the site by {{ ($working->status === 'applying' ? $working->site_user : $working->undo_user) ?: 'a site user' }}, <time datetime="{{ $since?->toIso8601String() }}">{{ $when($since) }}</time>.</p>
                @if ($stopped($working->updated_at))
                    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>Nothing was heard from the site for over {{ \App\Publishing\SiteSync::STOPPED_HOURS }} hours. On the site, open Tools, Brain Bank and press Resume (or Undo). No new batch is prepared until it ends.</span></p>
                @else
                    <p class="muted">No new batch is prepared until the site finishes it.</p>
                @endif
            @elseif ($ready)
                <div class="card-head">
                    <span class="row-title"><a href="{{ route('site-sync.batch', $ready->id) }}">Change batch {{ $ready->number }}</a></span>
                    @include('site-sync._chip', ['batch' => $ready])
                </div>
                <p class="row-meta">{{ number_format($ready->products_set) }} {{ \Illuminate\Support\Str::plural('product', $ready->products_set) }} updated · {{ number_format($ready->products_cleared) }} cleared · {{ number_format($ready->facts) }} {{ \Illuminate\Support\Str::plural('fact', $ready->facts) }} · prepared <time datetime="{{ $ready->created_at->toIso8601String() }}">{{ $when($ready->created_at) }}</time>{{ $ready->preparer ? ' by '.$ready->preparer->name : '' }}</p>
                @if ($ready->facts_removed > 0)
                    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>{{ number_format($ready->facts_removed) }} {{ $ready->facts_removed === 1 ? 'fact the site shows is' : 'facts the site shows are' }} no longer public, or no longer the company's value. Apply this batch soon, so the site stops showing {{ $ready->facts_removed === 1 ? 'it' : 'them' }} as {{ $ready->facts_removed === 1 ? 'it is' : 'they are' }}.</span></p>
                @endif
                <p class="muted">Someone with administrator rights on the site opens Tools, Brain Bank, checks the list and presses Apply. A newer change of the public copy replaces this batch until then.</p>
            @else
                <p class="muted">Nothing waits: the site shows what the public copy holds{{ $shown['products'] === 0 ? ', which is nothing yet' : '' }}. A batch is prepared by itself within five minutes of a change of the public copy.</p>
            @endif
            @if ($canPrepare && ! $working)
                <p class="muted" id="full-help">A full batch sends every product of the public copy again, and the site clears every product the batch does not name. Use it after the site was restored from a backup, moved, or had the plugin reinstalled.</p>
            @endif
        </section>

        <section class="card stack" aria-labelledby="exports">
            <h2 id="exports">Latest exports from the site</h2>
            @if ($exports->isEmpty())
                <p class="muted">The site has not sent a family yet.</p>
            @else
                <ul class="list">
                    @foreach ($exports as $export)
                        <li class="row">
                            <div class="stack-sm">
                                <span class="row-title">{{ $export->family_name }}</span>
                                <span class="row-meta">{{ number_format($export->items_received) }} of {{ number_format($export->items_expected) }} products · {{ ucfirst($export->status) }}{{ $export->site_user ? ' · sent by '.$export->site_user : '' }} · <time datetime="{{ $export->created_at->toIso8601String() }}">{{ $export->created_at->format('j M, H:i') }}</time> UTC</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <section class="stack" aria-labelledby="history">
        <h2 id="history">Change batches</h2>
        @if ($batches->isEmpty())
            <div class="card empty"><p class="muted">No change batch yet.</p></div>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-label="Table of change batches">
                <table class="table">
                    <caption class="visually-hidden">Change batches for the site, newest first</caption>
                    <thead>
                        <tr>
                            <th scope="col">Batch</th>
                            <th scope="col">State</th>
                            <th scope="col" class="num">Updated</th>
                            <th scope="col" class="num">Cleared</th>
                            <th scope="col" class="num">Facts</th>
                            <th scope="col">On the site by</th>
                            <th scope="col">When</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($batches as $batch)
                            @php $at = $batch->undone_at ?? $batch->applied_at ?? $batch->undo_started_at ?? $batch->started_at; @endphp
                            <tr>
                                <th scope="row"><a href="{{ route('site-sync.batch', $batch->id) }}">Batch {{ $batch->number }}</a>@if ($batch->full) <span class="row-meta">full</span>@endif</th>
                                <td>@include('site-sync._chip', ['batch' => $batch])</td>
                                <td class="num">{{ number_format($batch->products_set) }}</td>
                                <td class="num">{{ number_format($batch->products_cleared) }}</td>
                                <td class="num">{{ number_format($batch->facts) }}</td>
                                <td>{{ in_array($batch->status, ['undoing', 'undone'], true) ? $batch->undo_user : $batch->site_user }}</td>
                                <td>@if ($at)<time datetime="{{ $at->toIso8601String() }}">{{ $at->format('j M Y, H:i') }}</time>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $batches->links('pagination') }}
        @endif
        @if ($replaced > 0)
            <p class="muted">{{ number_format($replaced) }} {{ $replaced === 1 ? 'batch was' : 'batches were' }} replaced by a newer one before the site applied {{ $replaced === 1 ? 'it' : 'them' }}, and {{ $replaced === 1 ? 'is' : 'are' }} not listed.</p>
        @endif
    </section>
@endif
@endsection
