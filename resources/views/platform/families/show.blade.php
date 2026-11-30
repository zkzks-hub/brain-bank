{{--
    One product family, its pipeline, its products and their defect report (system plan A6).
    On the platform (Super Admin) and on the knowledge desk (App\Http\Controllers\Knowledge\FamilyController):
    there, running a step needs K1 ($canRun) and the report download K1 or M4 ($canExport).
--}}
@extends('shell')

@section('title', $family->name.' · Families')

@if ($progress['live'])
    {{-- While work runs: news every few seconds by script (public/js/live.js); without scripts the page reloads itself. --}}
    @push('scripts')
        <x-script src="js/live.js" />
    @endpush
    @section('head')
        <noscript><meta http-equiv="refresh" content="{{ \App\Knowledge\ReadingProgress::RELOAD }}"></noscript>
    @endsection
@endif

@section('content')
@php
    $kinds = \App\Models\CatalogDefect::KINDS;
    $counts = $report ? ($family->defect_counts ?? []) : [];
    $latest = $family->latestExport;
    $busy = $family->checkIsBusy();
    $stuck = $family->checkIsStuck();
    $canRun = auth()->user()->holds('K1', $company);
    $canExport = $canRun || auth()->user()->holds('M4', $company);
@endphp
<a class="back-link" href="{{ \App\Knowledge\Screens::route('families', $company) }}"><x-icon name="arrow-left" />Product families</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $family->name }}</h1>
        <div class="cluster">
            @include('platform.families._check', ['family' => $family])
            <span class="muted">{{ $family->slug }}@if ($family->site_term_id) · term {{ $family->site_term_id }}@endif</span>
        </div>
    </div>
    @if ($export && ($canRun || ($report && $canExport)))
        <div class="page-head-actions">
            @if ($report && $canExport)
                <a class="btn btn-ghost" href="{{ \App\Knowledge\Screens::route('families.csv', $company, [$family->id]) }}"><x-icon name="draft" />Download the report</a>
            @endif
            @if ($canRun)
                <form method="post" action="{{ \App\Knowledge\Screens::route('families.check', $company, [$family->id]) }}">
                    @csrf
                    <button type="submit" class="btn btn-secondary" @disabled($busy)><x-icon name="undo" />{{ $family->checked_export_id ? 'Check again' : 'Check now' }}</button>
                </form>
            @endif
        </div>
    @endif
</div>

@unless ($canRun)
    <p class="muted measure">You can look at this family. Running its steps needs the switch "Edit facts and sources" (K1).</p>
@endunless
@if ($stuck)
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>The last check seems stuck.</strong> It has not moved for {{ \App\Models\CatalogFamily::STUCK_MINUTES }} minutes. Start it again. If it gets stuck again, the background work is not running: see Troubleshooting in the help.</span></p>
@endif
@if ($family->check_status === 'failed')
    <p class="alert alert-error"><x-icon name="alert-circle" /><span><strong>The last check stopped.</strong> {{ $family->check_error }} Press Check again; if it stops again, the activity log and the failed jobs show more.</span></p>
@endif
@if ($latest && $latest->id !== $family->current_export_id)
    @if ($latest->status === 'receiving')
        <p class="alert alert-info"><x-icon name="info" /><span>A newer export is arriving ({{ $latest->chunks_received }} of {{ $latest->chunks_expected }} parts). This page switches to it when it is complete.</span></p>
    @elseif ($latest->status === 'failed')
        <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>The latest export did not finish.</strong> {{ $latest->failed_reason }} @if ($export) The report below is from the export of {{ $export->completed_at?->format('j M Y, H:i') }} UTC.@endif</span></p>
    @endif
@endif

<section class="card stack" aria-labelledby="pipeline" @if ($progress['live']) data-live-url="{{ \App\Knowledge\Screens::route('families.live', $company, [$family->id]) }}" data-live-every="{{ \App\Knowledge\ReadingProgress::EVERY }}" data-live-phase="{{ $progress['phase'] }}" data-live-status="pipeline-news" @endif>
    <h2 id="pipeline">Pipeline</h2>
    {{-- Read out when a step changes state (finished, stopped, waits for AI), not at every count. --}}
    <p class="visually-hidden" id="pipeline-news" role="status" aria-live="polite"></p>
    <ol class="steps">
        <li class="{{ $export ? 'step-done' : '' }}">
            <span class="step-title">1. Export from the site</span>
            <span class="row-meta">
                @if ($export)
                    {{ number_format($export->items_received) }} products, finished {{ $export->completed_at?->format('j M Y, H:i') }} UTC{{ $export->site_user ? ", sent by {$export->site_user}" : "" }}.
                    @if ($statuses->count() > 1 || $statuses->keys()->first() !== 'publish')
                        {{ $statuses->map(fn ($n, $s) => number_format($n).' '.$s)->implode(', ') }}.
                    @endif
                    @if (auth()->user()->is_super_admin)
                        <a href="{{ route('platform.companies.site.export', [$company, $export->id]) }}">Open the export</a>
                    @endif
                @else
                    No complete export yet.
                @endif
            </span>
        </li>
        <li class="{{ $report ? 'step-done' : '' }}">
            <span class="step-title">2. Defect report</span>
            <span class="row-meta">
                @if ($report)
                    Made {{ $family->checked_at?->format('j M Y, H:i') }} UTC: {{ number_format($family->defects) }} {{ $family->defects === 1 ? 'defect' : 'defects' }} on {{ number_format($family->products_with_defects) }} of {{ number_format($export->items_received) }} products.
                @elseif ($busy)
                    {{ \App\Models\CatalogFamily::CHECK_STATUSES[$family->check_status] }}. The report appears here within a minute or two.
                @elseif ($stuck)
                    The check seems stuck. Start it again with {{ $family->checked_export_id ? 'Check again' : 'Check now' }}.
                @elseif ($export)
                    Not made yet for this export.
                @else
                    Made when the export is complete.
                @endif
            </span>
        </li>
        @php
            $sourcesTotal = array_sum($sources);
            $listing = $family->sourcesAreBusy();
            $listed = $family->sources_status === 'done' && $family->sources_export_id === $family->current_export_id;
        @endphp
        <li class="{{ $listed && $sourcesTotal > 0 && ($sources['stored'] ?? 0) === $sourcesTotal - ($sources['blocked'] ?? 0) ? 'step-done' : '' }}">
            <span class="step-title">3. Snapshots of the sources</span>
            <span class="row-meta">
                @if ($family->sources_status === 'failed')
                    Listing the sources stopped: {{ $family->sources_error }}
                @elseif ($family->sourcesAreStuck())
                    Listing the sources seems stuck: it has not moved for {{ \App\Models\CatalogFamily::STUCK_MINUTES }} minutes. List them again.
                @elseif ($listing)
                    {{ \App\Models\CatalogFamily::SOURCES_STATUSES[$family->sources_status] }}. Product page, datasheets and manufacturer pages appear within a minute or two.
                @elseif (! $export)
                    Product page, datasheets and manufacturer pages, stored with their date, once the export is complete.
                @elseif ($sourcesTotal === 0)
                    {{ $listed ? 'No sources found in this export.' : 'Not listed yet for this export.' }}
                @else
                    {{ number_format($sources['stored'] ?? 0) }} of {{ number_format($sourcesTotal) }} stored{{ ($sources['waiting'] ?? 0) ? ', '.number_format($sources['waiting']).' waiting' : '' }}{{ ($sources['failed'] ?? 0) ? ', '.number_format($sources['failed']).' failed' : '' }}{{ ($sources['blocked'] ?? 0) ? ', '.number_format($sources['blocked']).' not on the allowed list' : '' }}.
                    @if ($family->sources_at)Listed {{ $family->sources_at->format('j M Y, H:i') }} UTC.@endif
                @endif
                @if ($export)
                    <a href="{{ \App\Knowledge\Screens::route('sources', $company, ['family' => $family->id]) }}">Open the sources</a>
                @endif
            </span>
            @if ($export && ! $listing && $canRun)
                <form method="post" action="{{ \App\Knowledge\Screens::route('families.sources', $company, [$family->id]) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="undo" />List again</button>
                </form>
            @endif
        </li>
        @include('platform.families._reading', ['reading' => $reading, 'progress' => $progress])
        @include('platform.families._facts', ['facts' => $facts])
        @include('platform.families._cards', ['cards' => $cards, 'draftState' => $draftState])
    </ol>
</section>

@if ($export)
    <section class="stack" aria-labelledby="products">
        <h2 id="products">Products</h2>
        @if ($report && $family->defects > 0)
            <nav class="subnav subnav-wrap" aria-label="Show">
                <a href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id]) }}" @if (! $only) aria-current="page" @endif>All {{ number_format($export->items_received) }}</a>
                <a href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id, 'defects' => 1]) }}" @if ($only && ! $kind) aria-current="page" @endif>With defects {{ number_format($family->products_with_defects) }}</a>
                @foreach ($counts as $k => $n)
                    <a href="{{ \App\Knowledge\Screens::route('families.show', $company, [$family->id, 'kind' => $k]) }}" @if ($kind === $k) aria-current="page" @endif>{{ $kinds[$k] ?? $k }} {{ number_format($n) }}</a>
                @endforeach
            </nav>
        @endif

        @if ($items->isEmpty())
            <div class="card empty"><p class="muted">{{ $only ? 'No product has this defect.' : 'No products arrived in this export.' }}</p></div>
        @else
            <ul class="card list product-list">
                @foreach ($items as $item)
                    @php
                        $found = $defects[$item->id] ?? collect();
                    @endphp
                    <li class="stack-sm">
                        <div class="row">
                            <div class="row-main">
                                <span class="row-title">{{ $item->title !== '' ? $item->title : '(no title)' }}</span>
                                <span class="row-meta">{{ $item->sku ?? 'No code' }} · {{ $item->status }} · #{{ $item->site_id }}@if ($item->url && preg_match('#^https?://#i', $item->url)) · <a href="{{ $item->url }}" rel="noopener noreferrer" target="_blank">On the site</a>@endif</span>
                            </div>
                            @if ($report)
                                @if ($found->isEmpty())
                                    <span class="chip chip-success"><x-icon name="check" />No defects</span>
                                @else
                                    <span class="chip chip-warning">{{ $found->count() }}</span>
                                @endif
                            @endif
                        </div>
                        @if ($found->isNotEmpty())
                            <ul class="defects">
                                @foreach ($found as $defect)
                                    <li>
                                        <span class="chip {{ in_array($defect->kind, ['duplicate_code', 'contradiction', 'broken_html'], true) ? 'chip-danger' : '' }}">{{ $kinds[$defect->kind] ?? $defect->kind }}</span>
                                        <span class="defect-detail">{{ $defect->detail }}</span>
                                        @if ($defect->sample)
                                            <code class="defect-sample">{{ $defect->sample }}</code>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
            @include('pagination', ['paginator' => $items])
        @endif
    </section>
@endif
@endsection
