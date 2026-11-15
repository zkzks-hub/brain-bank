{{-- Publishing (S9 part 1, plan A12 and the CEO's sign-off; docs/PUBLISHING.md): the signed policy, the open batch, the public copy, past batches and recent withdrawals. --}}
@extends('shell')

@section('title', 'Publish')

@section('content')
@php
    $name = fn ($user) => $user ? ($user->is_super_admin ? $user->name.' (Super Admin)' : $user->name) : 'Someone';
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Publish</h1>
        <p class="muted measure">What {{ $company->name }} lets customers see. A fact reaches the public copy only when it is approved, made public, of a kind the signed policy allows, and in a signed publish batch. The public copy is a separate database: the public advisor can read nothing else.</p>
    </div>
    @if ($canPrepare && ! $open && $policy)
        <div class="page-head-actions">
            <form method="post" action="{{ route('publish.prepare') }}">
                @csrf
                <button type="submit" class="btn"><x-icon name="plus" />Prepare a batch</button>
            </form>
        </div>
    @endif
</div>

@include('publish._subnav', ['here' => 'index'])

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

<section class="tiles tiles-4" aria-label="The public copy">
    <div class="tile">
        <span class="tile-label"><x-icon name="globe" />In the public copy</span>
        <span class="stat-value">{{ $stats ? number_format($stats->facts) : '0' }}</span>
        <span class="row-meta">facts on {{ $stats ? number_format($stats->entities) : '0' }} products</span>
    </div>
    <div class="tile">
        <span class="tile-label"><x-icon name="check-circle" />Approved and public</span>
        <span class="stat-value">{{ number_format($waiting['eligible']) }}</span>
        <span class="row-meta">allowed by the policy: in the copy, or waiting for a batch</span>
    </div>
    <div class="tile">
        <span class="tile-label"><x-icon name="lock" />Approved, still internal</span>
        <span class="stat-value">{{ number_format($waiting['internalSettled']) }}</span>
        <span class="row-meta">of kinds the policy allows</span>
    </div>
    <div class="tile">
        <span class="tile-label"><x-icon name="undo" />Withdrawn this week</span>
        <span class="stat-value">{{ number_format($withdrawnWeek) }}</span>
        <span class="row-meta">taken out at once, without a batch</span>
    </div>
</section>
@if ($stats === null)
    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The public database cannot be reached right now, so the public copy numbers are missing. Publishing waits until it is back.</span></p>
@elseif ($stats)
    <p class="muted">The public copy comes from batch {{ $stats->batch_number ?: 'none' }}, under version {{ $stats->policy_version }} of the policy.</p>
@endif

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="open">
            <h2 id="open">Next batch</h2>
            @if (! $policy)
                <p class="muted">Nothing can be published before the policy table is signed.</p>
                <p><a class="btn btn-secondary" href="{{ route('publish.policy') }}"><x-icon name="arrow-right" />Open the policy table</a></p>
            @elseif ($open)
                <div class="card-head">
                    <span class="row-title"><a href="{{ route('publish.batch', $open->id) }}">Batch {{ $open->number }}</a></span>
                    @include('publish._chip', ['batch' => $open])
                </div>
                <p class="row-meta">{{ number_format($open->added) }} added · {{ number_format($open->changed) }} changed · {{ number_format($open->removed) }} removed · prepared by {{ $name($open->preparer) }} on <time datetime="{{ $open->created_at->toIso8601String() }}">{{ $open->created_at->format('j M Y, H:i') }}</time> UTC</p>
                @if ($open->status === 'prepared' && $canSign && (int) $open->prepared_by !== auth()->id())
                    <p><a class="btn" href="{{ route('publish.batch', $open->id) }}"><x-icon name="pencil" />Read and sign</a></p>
                @else
                    <p><a class="btn btn-secondary" href="{{ route('publish.batch', $open->id) }}"><x-icon name="arrow-right" />Open batch {{ $open->number }}</a></p>
                @endif
            @elseif ($canPrepare)
                <p class="muted">No batch is open. Preparing one lists every fact the public copy would add, change or remove; nothing leaves before it is signed.</p>
            @else
                <p class="muted">No batch is open. People with the switch "Prepare publish batches" (K4) prepare them.</p>
            @endif
        </section>

    </div>

    <div class="stack-lg">
        <section class="card stack" aria-labelledby="policy">
            <h2 id="policy">Policy table</h2>
            @if ($policy)
                <p class="muted">Version {{ $policy->version }}, signed on <time datetime="{{ $policy->signed_at?->toIso8601String() }}">{{ $policy->signed_at?->format('j M Y') }}</time>.</p>
                <ul class="list">
                    @foreach (\App\Models\Statement::KINDS as $kind => $label)
                        <li class="row">
                            <span class="row-title">{{ $label }}</span>
                            @if (($policy->rules[$kind] ?? 'internal') === 'public')
                                <span class="chip chip-success"><x-icon name="globe" />May be public</span>
                            @else
                                <span class="chip chip-brass"><x-icon name="lock" />Internal only</span>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="muted">Not signed yet.</p>
            @endif
            @if ($proposal)
                <p class="alert alert-warning"><x-icon name="clock" /><span>Version {{ $proposal->version }} waits for a signature.</span></p>
            @endif
            <p><a href="{{ route('publish.policy') }}">{{ $canPropose ? 'See or change the policy table' : 'See the policy table' }}</a></p>
        </section>

        <section class="card stack" aria-labelledby="withdrawn">
            <h2 id="withdrawn">Withdrawn this week</h2>
            @if ($withdrawals->isEmpty())
                <p class="muted">Nothing. A fact leaves the public copy at once when it is made internal, held by a reviewer, no longer approved, its kind turns internal, or its value changes.</p>
            @else
                <ul class="list">
                    @foreach ($withdrawals as $withdrawal)
                        @php $p = $products[$withdrawal->site_id] ?? null; @endphp
                        <li class="row">
                            <div class="stack-sm">
                                <span class="row-title"><a href="{{ route('knowledge.facts.show', $withdrawal->fact_id) }}">{{ $withdrawal->row['attribute'] ?? 'Fact' }}</a></span>
                                <span class="row-meta">{{ $p?->title ?: 'Product #'.$withdrawal->site_id }} · {{ \App\Publishing\PublicCopy::REASONS[$withdrawal->reason] ?? $withdrawal->reason }} · <time datetime="{{ $withdrawal->created_at->toIso8601String() }}">{{ $withdrawal->created_at->format('j M, H:i') }}</time> UTC</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>

<section class="stack" aria-labelledby="history">
    <h2 id="history">Batches</h2>
    @if ($batches->isEmpty())
        <div class="card empty"><p class="muted">No batch yet.</p></div>
    @else
        <div class="table-wrap" tabindex="0" role="region" aria-label="Table of publish batches">
            <table class="table">
                <caption class="visually-hidden">Publish batches, newest first</caption>
                <thead>
                    <tr>
                        <th scope="col">Batch</th>
                        <th scope="col">State</th>
                        <th scope="col" class="num">Added</th>
                        <th scope="col" class="num">Changed</th>
                        <th scope="col" class="num">Removed</th>
                        <th scope="col">Signed by</th>
                        <th scope="col">Published</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($batches as $batch)
                        <tr>
                            <th scope="row"><a href="{{ route('publish.batch', $batch->id) }}">Batch {{ $batch->number }}</a></th>
                            <td>@include('publish._chip', ['batch' => $batch])</td>
                            <td class="num">{{ number_format($batch->added) }}</td>
                            <td class="num">{{ number_format($batch->changed) }}</td>
                            <td class="num">{{ number_format($batch->removed) }}</td>
                            <td>{{ $batch->signer?->name ?? '' }}</td>
                            <td>@if ($batch->published_at)<time datetime="{{ $batch->published_at->toIso8601String() }}">{{ $batch->published_at->format('j M Y') }}</time>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $batches->links('pagination') }}
    @endif
</section>
@endsection
