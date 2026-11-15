{{-- One publish batch (S9 part 1, plan A12 and the CEO's sign-off; docs/PUBLISHING.md): what it adds, changes and removes, and its signature, publishing and roll back. --}}
@extends('shell')

@section('title', 'Batch '.$batch->number)

@section('content')
@php
    $name = fn ($user) => $user ? ($user->is_super_admin ? $user->name.' (Super Admin)' : $user->name) : 'someone';
    $kinds = \App\Models\Statement::KINDS;
    $value = fn (?array $row) => $row ? \App\Models\Fact::join($row['value'] ?? '', $row['unit'] ?? null) : '';
    $tabs = ['' => 'All '.number_format($batch->size()), 'add' => 'Added '.number_format($batch->added), 'change' => 'Changed '.number_format($batch->changed), 'remove' => 'Removed '.number_format($batch->removed)];
@endphp
<div class="page-head">
    <div class="stack-sm">
        <a class="back-link" href="{{ route('publish') }}"><x-icon name="arrow-left" />Publish</a>
        <h1>Batch {{ $batch->number }}</h1>
        <p>@include('publish._chip', ['batch' => $batch])</p>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif
@if ($batch->error)
    <p class="alert alert-error" role="alert"><x-icon name="alert-triangle" /><span>{{ $batch->error }}</span></p>
@endif

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About this batch</h2>
            <dl class="details">
                <div><dt>Added</dt><dd>{{ number_format($batch->added) }}</dd></div>
                <div><dt>Changed</dt><dd>{{ number_format($batch->changed) }}</dd></div>
                <div><dt>Removed</dt><dd>{{ number_format($batch->removed) }}</dd></div>
                <div><dt>Policy</dt><dd>Version {{ $batch->policy?->version }}</dd></div>
                <div><dt>Prepared</dt><dd>{{ $name($batch->preparer) }}, {{ $batch->created_at->format('j M Y, H:i') }} UTC</dd></div>
                @if ($batch->signed_at)
                    <div><dt>Signed</dt><dd>{{ $name($batch->signer) }}, {{ $batch->signed_at->format('j M Y, H:i') }} UTC</dd></div>
                @endif
                @if ($batch->published_at)
                    <div><dt>Published</dt><dd>{{ $batch->published_at->format('j M Y, H:i') }} UTC</dd></div>
                @endif
                @if ($batch->rolled_back_at)
                    <div><dt>Rolled back</dt><dd>{{ $name($batch->roller) }}, {{ $batch->rolled_back_at->format('j M Y, H:i') }} UTC</dd></div>
                @endif
            </dl>
            @if ($batch->more > 0)
                <p class="muted">{{ number_format($batch->more) }} more differences wait for the next batch: a batch holds at most {{ number_format(\App\Publishing\Batches::MAX_ITEMS) }}.</p>
            @endif
            @if ($batch->skipped > 0)
                <p class="muted">{{ number_format($batch->skipped) }} {{ $batch->skipped === 1 ? 'fact was' : 'facts were' }} left out when it was published: by then {{ $batch->skipped === 1 ? 'it was' : 'they were' }} no longer allowed, or the value had changed.</p>
            @endif
            @if ($batch->status === 'rolled_back')
                <p class="muted">The roll back took back what this batch added and changed, and put back {{ number_format($batch->restored) }} of what it removed or changed. {{ number_format($batch->left_out) }} could not be put back: no longer allowed, or no longer the company's value.</p>
            @endif
            @if ($batch->reason)
                <p><strong>Why it was rolled back:</strong> {{ $batch->reason }}</p>
            @endif
            @if ($batch->status === 'stale')
                <p class="muted">The knowledge or the policy changed after this batch was prepared, so it can no longer be signed. Prepare a new one.</p>
            @endif
        </section>

        <section class="stack" aria-labelledby="items">
            <h2 id="items">What changes in the public copy</h2>
            <nav class="subnav subnav-wrap" aria-label="Show">
                @foreach ($tabs as $key => $label)
                    <a href="{{ route('publish.batch', array_filter(['batch' => $batch->id, 'show' => $key ?: null])) }}" @if ($show === ($key ?: null)) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
            @if ($items->isEmpty())
                <div class="card empty"><p class="muted">Nothing in this view.</p></div>
            @else
                <div class="table-wrap" tabindex="0" role="region" aria-label="Table of what this batch changes">
                    <table class="table">
                        <caption class="visually-hidden">Facts this batch adds, changes or removes</caption>
                        <thead>
                            <tr>
                                <th scope="col">Product</th>
                                <th scope="col">Fact</th>
                                <th scope="col">Change</th>
                                <th scope="col">Public now</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($items as $item)
                                @php
                                    $p = $products[$item->site_id] ?? null;
                                    $row = $item->after ?? $item->before;
                                @endphp
                                <tr>
                                    <td>
                                        <div>{{ $p?->title ?: 'Product #'.$item->site_id }}</div>
                                        @if ($p?->sku)<div class="row-meta">{{ $p->sku }}</div>@endif
                                    </td>
                                    <td>
                                        <div>
                                            @if (isset($facts[$item->fact_id]))
                                                <a href="{{ route('knowledge.facts.show', $item->fact_id) }}">{{ $row['attribute'] ?? 'Fact' }}</a>
                                            @else
                                                {{ $row['attribute'] ?? 'Fact' }}
                                            @endif
                                        </div>
                                        <div class="row-meta">{{ $kinds[$row['kind'] ?? ''] ?? '' }}</div>
                                    </td>
                                    <td class="change">
                                        @if ($item->action === 'add')
                                            <span class="chip chip-success"><x-icon name="plus" />Added</span> <b>{{ $value($item->after) }}</b>
                                        @elseif ($item->action === 'change')
                                            <span class="chip chip-info"><x-icon name="pencil" />Changed</span>
                                            @if ($value($item->before) === $value($item->after))
                                                <b>{{ $value($item->after) }}</b>
                                            @else
                                                {{ $value($item->before) }} → <b>{{ $value($item->after) }}</b>
                                            @endif
                                            @if (($item->before['attribute'] ?? null) !== ($item->after['attribute'] ?? null))
                                                <div class="row-meta">Name: {{ $item->before['attribute'] ?? '' }} → {{ $item->after['attribute'] ?? '' }}</div>
                                            @endif
                                        @else
                                            <span class="chip chip-danger"><x-icon name="x" />Removed</span> <s>{{ $value($item->before) }}</s>
                                        @endif
                                    </td>
                                    <td>{{ $item->outcome ? (\App\Models\PublishItem::OUTCOMES[$item->outcome] ?? $item->outcome) : 'Not yet' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                {{ $items->links('pagination') }}
            @endif
        </section>
    </div>

    <section class="card stack" aria-labelledby="act">
        <h2 id="act">
            @switch ($batch->status)
                @case('prepared') Signature @break
                @case('published') Roll back @break
                @default State
            @endswitch
        </h2>
        @if ($batch->status === 'prepared')
            @if ($canSign)
                <p class="muted">Read the list first. Signing publishes it in the background within a few minutes. Each fact is checked once more when it is published: one that is no longer allowed is left out.</p>
                @include('publish._sign', ['action' => route('publish.sign', $batch->id), 'label' => 'Sign and publish', 'id' => 'batch-password'])
            @elseif ($ownBatch)
                <p class="muted">You prepared this batch, so another person of the company with the switch "Sign publish batches" (K5) signs it. They are told on the bell.</p>
            @else
                <p class="muted">A person of the company with the switch "Sign publish batches" (K5) signs it.</p>
            @endif
        @elseif (in_array($batch->status, ['signed', 'publishing'], true))
            <p class="muted">Signed. It is written to the public copy in the background; this page shows the result when it is done.</p>
        @elseif ($batch->status === 'rolling_back')
            <p class="muted">The roll back runs in the background; this page shows the result when it is done.</p>
        @elseif ($batch->status === 'failed')
            <p class="muted">Nothing of this batch was written. Try again, or discard it and prepare a new one.</p>
            @if ($canEnd)
                <form method="post" action="{{ route('publish.retry', $batch->id) }}">
                    @csrf
                    <button type="submit" class="btn"><x-icon name="undo" />Try again</button>
                </form>
            @endif
        @elseif ($batch->status === 'published')
            @if ($latest && $canRollBack)
                <p class="muted">Takes back what this batch added and changed. What it removed comes back while it is still allowed and still the company's value.</p>
                <form method="post" action="{{ route('publish.roll-back', $batch->id) }}" class="stack-sm">
                    @csrf
                    <div class="field">
                        <label class="label" for="roll-back-reason">Why</label>
                        <input class="input" id="roll-back-reason" name="reason" required maxlength="{{ \App\Publishing\Batches::REASON_MAX }}" autocomplete="off"
                               @error('reason') aria-invalid="true" aria-describedby="roll-back-error" @enderror>
                        @error('reason')
                            <p class="field-error" id="roll-back-error"><x-icon name="alert-circle" />{{ $message }}</p>
                        @enderror
                    </div>
                    <p><button type="submit" class="btn btn-danger"><x-icon name="undo" />Roll back batch {{ $batch->number }}</button></p>
                </form>
            @elseif ($latest)
                <p class="muted">People who prepare (K4) or sign (K5) publish batches can roll back the latest one.</p>
            @else
                <p class="muted">A later batch was published after this one. Only the latest published batch can be rolled back.</p>
            @endif
        @else
            <p class="muted">{{ $batch->label() }}. Nothing more can be done with this batch.</p>
        @endif
        @if (in_array($batch->status, ['prepared', 'failed'], true) && $canEnd)
            <form method="post" action="{{ route('publish.discard', $batch->id) }}">
                @csrf
                <button type="submit" class="btn btn-ghost"><x-icon name="x" />Discard this batch</button>
            </form>
        @endif
    </section>
</div>
@endsection
