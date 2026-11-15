{{-- One change batch for the site (S9 part 2; docs/SITE-SYNC.md): each product it updates or clears, with the facts before and after, and its state on the site. --}}
@extends('shell')

@section('title', 'Change batch '.$batch->number)

@section('content')
@php
    $kinds = \App\Models\Statement::KINDS;
    $line = fn (array $fact) => ($kinds[$fact['kind'] ?? ''] ?? '').': '.($fact['attribute'] ?? '').' '.\App\Models\Fact::join($fact['value'] ?? '', $fact['unit'] ?? null);
    $when = fn ($at) => $at ? $at->format('j M Y, H:i').' UTC' : '';
    $tabs = ['' => 'All '.number_format($batch->products()), 'set' => 'Updated '.number_format($batch->products_set), 'clear' => 'Cleared '.number_format($batch->products_cleared)];
@endphp
<div class="page-head">
    <div class="stack-sm">
        <a class="back-link" href="{{ route('site-sync') }}"><x-icon name="arrow-left" />Site sync</a>
        <h1>Change batch {{ $batch->number }}</h1>
        <p>@include('site-sync._chip', ['batch' => $batch])</p>
    </div>
</div>

@if (session('status'))
    <div class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></div>
@endif

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About this batch</h2>
            <dl class="details">
                <div><dt>Products updated</dt><dd>{{ number_format($batch->products_set) }}</dd></div>
                <div><dt>Products cleared</dt><dd>{{ number_format($batch->products_cleared) }}</dd></div>
                <div><dt>Facts written</dt><dd>{{ number_format($batch->facts) }}</dd></div>
                <div><dt>Facts leaving or changing</dt><dd>{{ number_format($batch->facts_removed) }}</dd></div>
                <div><dt>Prepared</dt><dd>{{ $batch->preparer ? $batch->preparer->name.($batch->preparer->is_super_admin ? ' (Super Admin)' : '') : 'By Brain Bank, after a change of the public copy' }}, {{ $when($batch->created_at) }}</dd></div>
                @if ($batch->public_batch)
                    <div><dt>Public copy</dt><dd>From publish batch {{ $batch->public_batch }}</dd></div>
                @endif
                @if ($batch->started_at)
                    <div><dt>Applying started</dt><dd>{{ $batch->site_user ?: 'A site user' }}, {{ $when($batch->started_at) }}</dd></div>
                @endif
                @if ($batch->applied_at)
                    <div><dt>Applied</dt><dd>{{ $batch->site_user ?: 'A site user' }}, {{ $when($batch->applied_at) }}</dd></div>
                @endif
                @if ($batch->undo_started_at)
                    <div><dt>Undo started</dt><dd>{{ $batch->undo_user ?: 'A site user' }}, {{ $when($batch->undo_started_at) }}</dd></div>
                @endif
                @if ($batch->undone_at)
                    <div><dt>Undone</dt><dd>{{ $batch->undo_user ?: 'A site user' }}, {{ $when($batch->undone_at) }}</dd></div>
                @endif
                @if ($batch->plugin_version)
                    <div><dt>Connector plugin</dt><dd>{{ $batch->plugin_version }}</dd></div>
                @endif
            </dl>
            @if ($batch->full)
                <p class="muted">A full batch: every product of the public copy is written again, and the site clears every product this batch does not name.</p>
            @endif
            @if ($batch->more > 0)
                <p class="muted">{{ number_format($batch->more) }} more products wait for the next batch: a batch holds at most {{ number_format(\App\Publishing\SiteSync::MAX_PRODUCTS) }}.</p>
            @endif
            @if ($batch->status === 'applied')
                <p class="muted">The site wrote {{ number_format($batch->written) }} {{ \Illuminate\Support\Str::plural('fact', $batch->written) }}.@if ($batch->missing > 0) {{ number_format($batch->missing) }} {{ $batch->missing === 1 ? 'product is' : 'products are' }} no longer on the site and {{ $batch->missing === 1 ? 'was' : 'were' }} skipped.@endif</p>
            @elseif ($batch->status === 'undone')
                <p class="muted">The undo put back {{ number_format($batch->restored) }} {{ \Illuminate\Support\Str::plural('fact', $batch->restored) }} the site showed before. {{ number_format($batch->left_out) }} could not be put back: no longer public. The next batch shows what the public copy holds now.</p>
            @elseif ($batch->status === 'replaced')
                <p class="muted">A newer change of the public copy replaced this batch before the site applied it. Nothing of it reached the site.</p>
            @endif
        </section>

        <section class="stack" aria-labelledby="items">
            <h2 id="items">Products in this batch</h2>
            <nav class="subnav subnav-wrap" aria-label="Show">
                @foreach ($tabs as $key => $label)
                    <a href="{{ route('site-sync.batch', array_filter(['batch' => $batch->id, 'show' => $key ?: null])) }}" @if ($show === ($key ?: null)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @if ($items->isEmpty())
                <div class="card empty"><p class="muted">Nothing in this view.</p></div>
            @else
                <div class="card"><ul class="list">
                    @foreach ($items as $item)
                        @php
                            $p = $products[$item->site_id] ?? null;
                            $after = $item->sent ?? $item->facts ?? [];
                            $leaving = \App\Publishing\SiteSync::leaving((array) $item->before, $after);
                        @endphp
                        <li class="row">
                            <div class="stack-sm row-main">
                                <span class="row-title">
                                    @if ($p?->url && preg_match('#^https?://#i', $p->url))<a href="{{ $p->url }}" rel="noopener noreferrer" target="_blank">{{ $p->title ?: 'Product #'.$item->site_id }}<span class="visually-hidden"> (opens the site in a new tab)</span></a>@else{{ $p?->title ?: 'Product #'.$item->site_id }}@endif
                                </span>
                                <span class="row-meta">
                                    @if ($p?->sku){{ $p->sku }} · @endif
                                    {{ $item->action === 'set' ? 'Updated' : 'Cleared' }}: {{ number_format(count((array) $item->before)) }} → {{ number_format(count($after)) }} {{ \Illuminate\Support\Str::plural('fact', count($after)) }}
                                </span>
                                @if ($after !== [] || $leaving !== [])
                                    <details>
                                        <summary>See the facts</summary>
                                        @if ($after !== [])
                                            <p class="row-meta">On the site after this batch</p>
                                            <ul>
                                                @foreach ($after as $fact)<li>{{ $line($fact) }}</li>@endforeach
                                            </ul>
                                        @endif
                                        @if ($leaving !== [])
                                            <p class="row-meta">Leaving the site, or shown with a new value</p>
                                            <ul>
                                                @foreach ($leaving as $fact)<li><s>{{ $line($fact) }}</s></li>@endforeach
                                            </ul>
                                        @endif
                                    </details>
                                @endif
                            </div>
                            @if ($item->action === 'set')
                                <span class="chip chip-info"><x-icon name="pencil" />Updated</span>
                            @else
                                <span class="chip chip-danger"><x-icon name="x" />Cleared</span>
                            @endif
                        </li>
                    @endforeach
                </ul></div>
                {{ $items->links('pagination') }}
            @endif
        </section>
    </div>

    <section class="card stack" aria-labelledby="state">
        <h2 id="state">On the site</h2>
        @switch ($batch->status)
            @case('ready')
                <p class="muted">Waits for someone with administrator rights on the site: Tools, Brain Bank, Change batches, then Apply. The plugin shows this same list first.</p>
                @break
            @case('applying')
                <p class="muted">Being applied on the site. If it stopped, Resume on the site goes on from where it stopped, or Undo puts back what the products showed before.</p>
                @break
            @case('applied')
                @if ($undoable)
                    <p class="muted">This is the latest batch the site applied, so the site can undo it (Tools, Brain Bank, Undo). The products then show what they showed before, without anything that is no longer public.</p>
                @else
                    <p class="muted">Applied. A later batch reached the site after this one, so it can no longer be undone.</p>
                @endif
                @break
            @case('undoing')
                <p class="muted">Being undone on the site. Resume on the site finishes it.</p>
                @break
            @default
                <p class="muted">{{ $batch->label() }}. Nothing more can be done with this batch.</p>
        @endswitch
    </section>
</div>
@endsection
