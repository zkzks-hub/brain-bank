{{--
    One advisor test run (S11 part 3, plan A15; docs/ADVISOR.md "Test set and gates"): its setup and state (the page
    checks again by itself while it runs), the four gates with their counts, and every question with the answer a
    visitor would have seen and why it failed a gate. Costs for CEOs and the Super Admin.
--}}
@extends('shell')

@section('title', 'Run #'.$run->id.' · Advisor test set')

@if ($checking)
    @section('head')
        <meta http-equiv="refresh" content="{{ \App\Http\Controllers\AdvisorTestController::CHECK_SECONDS }}">
    @endsection
@endif

@section('content')
@php
    $score = $run->gates;
    $kinds = \App\Advisor\TestSet::KINDS;
    $isLive = collect($live['models'])->contains(fn ($m) => $m->id === $run->ai_model_id) && $live['effort'] === $run->effort && $run->prompt_version === $version;
@endphp
<a class="back-link" href="{{ route('advisor.tests') }}"><x-icon name="arrow-left" />Advisor test set</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Run #{{ $run->id }}</h1>
        <p class="muted measure">
            {{ $run->setup() }} · prompt {{ $run->prompt_version }} · started <time datetime="{{ $run->created_at->toIso8601String() }}">{{ $run->created_at->format('j M Y, H:i') }}</time> UTC
            by {{ $run->starter?->name ?? 'a former colleague' }}.
            @if ($run->done_at) Ended <time datetime="{{ $run->done_at->toIso8601String() }}">{{ $run->done_at->format('H:i') }}</time> UTC.@endif
        </p>
        <p class="cluster">
            @include('advisor.tests._verdict', ['run' => $run])
            @if ($isLive)<span class="chip"><x-icon name="globe" />The setup visitors get</span>@endif
        </p>
    </div>
    @if ($canRun && $run->busy())
        <form method="post" action="{{ route('advisor.tests.stop', $run->id) }}">
            @csrf
            <button type="submit" class="btn btn-secondary"><x-icon name="pause" />Stop the run</button>
        </form>
    @endif
</div>

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif
@if (session('warning'))
    <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>{{ session('warning') }}</span></p>
@endif

@if ($run->busy())
    <p class="alert alert-info" role="status"><x-icon name="clock" /><span>{{ number_format($run->answered) }} of {{ number_format($run->cases) }} questions answered. The gates are scored when the last one is done.
        @if ($checking) This page checks again every {{ \App\Http\Controllers\AdvisorTestController::CHECK_SECONDS }} seconds. <a href="{{ route('advisor.tests.run', ['run' => $run->id, 'wait' => 'off']) }}">Stop checking by itself</a>.@else <a href="{{ route('advisor.tests.run', $run->id) }}">Check now</a>.@endif</span></p>
@elseif ($run->status === 'failed')
    <p class="alert alert-error" role="alert"><x-icon name="alert-triangle" /><span>The run stopped: {{ $run->error }} It does not count. Start a new one when the reason is fixed.</span></p>
@elseif ($run->status === 'stopped')
    <p class="alert alert-warning"><x-icon name="pause" /><span>Stopped part way, after {{ number_format($run->answered) }} of {{ number_format($run->cases) }} questions. It does not count.</span></p>
@endif

@if ($run->status === 'done' && $score)
    <section class="stack" aria-labelledby="gates">
        <h2 id="gates">The gates</h2>
        <div class="gate-grid">
            @foreach (\App\Advisor\Gates::GATES as $key => [$title, $about, $percent])
                <div class="tile">
                    <span class="tile-label">{{ $title }} <span class="muted">· {{ $percent }}% must pass</span></span>
                    <p>@include('advisor.tests._gate', ['g' => $score['gates'][$key]])</p>
                    <p class="hint">{{ $about }}</p>
                </div>
            @endforeach
        </div>
        @if ($score['short'] !== [])
            <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>Too few questions to pass: {{ implode('; ', $score['short']) }}.</span></p>
        @endif
        <p class="hint measure">
            {{ number_format($score['answered']) }} of {{ number_format($score['sets']['buyer']) }} buyer questions answered from the public copy.
            {{ number_format($score['errors']) }} {{ $score['errors'] === 1 ? 'question' : 'questions' }} the model could not answer (each counts as failed).
            {{ $run->seconds() !== null ? number_format($run->seconds(), 1).' s on average, '.number_format($run->ms_max / 1000, 1).' s the slowest.' : '' }}
            @if ($showCost) Usage ${{ number_format(\App\Billing\Pricing::price($company, (float) $run->cost), 4) }}.@endif
        </p>
    </section>
@endif

<section class="stack" aria-labelledby="answers">
    <div class="card-head">
        <h2 id="answers">Questions and answers</h2>
        <nav class="cluster" aria-label="Show">
            @foreach (\App\Http\Controllers\AdvisorTestController::RESULT_FILTERS as $key => $label)
                <a @class(['btn', 'btn-sm', 'btn-secondary' => $filter === $key, 'btn-ghost' => $filter !== $key]) href="{{ route('advisor.tests.run', ['run' => $run->id] + ($key === 'all' ? [] : ['show' => $key])) }}" @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
            @endforeach
        </nav>
    </div>
    @if ($results->isEmpty())
        <div class="card empty"><p class="muted">No question matches.</p></div>
    @else
        <ul class="list card test-list" aria-label="Questions of the run">
            @foreach ($results as $r)
                <li class="row result-row">
                    <div class="row-main">
                        <span class="row-title">{{ $r->question }}</span>
                        <span class="row-meta">
                            {{ $kinds[$r->kind][0] ?? $r->kind }}@if ($r->family) · {{ $r->family }}@endif
                            @if ((array) $r->right_products !== []) · right products: {{ collect($r->right_products)->map(fn ($id) => $names[(int) $id] ?? '#'.$id)->implode(', ') }}@endif
                            @if ($r->must_hand_over) · must be handed to the team @endif
                            @if ($r->ms) · {{ number_format($r->ms / 1000, 1) }} s @endif
                            @if ($showCost && $r->cost > 0) · ${{ number_format(\App\Billing\Pricing::price($company, (float) $r->cost), 4) }} @endif
                        </span>
                        @if ($r->status === 'queued')
                            <p class="muted">{{ $run->busy() ? 'Waiting to be answered.' : 'Not answered: the run ended first.' }}</p>
                        @else
                            @if ((array) $r->answer !== [])
                                <ul class="answer-list" role="list" aria-label="The answer a visitor would have read">
                                    @foreach ($r->answer as $sentence)
                                        <li>{{ $sentence['text'] }}
                                            @foreach ((array) ($sentence['sources'] ?? []) as $n)
                                                @php $s = collect($r->sources)->firstWhere('n', $n); @endphp
                                                <span class="row-meta">[{{ $s ? $s['product'].': '.$s['attribute'] : $n }}]</span>
                                            @endforeach
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if ($r->clarify)<p><em>{{ $r->clarify }}</em></p>@endif
                            @if ($r->missing)<p class="muted">Missing: {{ $r->missing }}</p>@endif
                            @if ((array) $r->products !== [])
                                <p class="row-meta">Products shown: {{ collect($r->products)->map(fn ($p) => ($p['code'] ?? null) ?: $p['title'])->implode(', ') }}</p>
                            @endif
                            @if ($r->error)<p class="result-why"><x-icon name="alert-triangle" />{{ $r->error }}</p>@endif
                            @foreach ((array) ($r->verdicts['why'] ?? []) as $gate => $why)
                                <p class="result-why"><x-icon name="x" />{{ \App\Advisor\Gates::GATES[$gate][0] ?? $gate }}: {{ $why }}</p>
                            @endforeach
                        @endif
                    </div>
                    <span class="cluster">
                        @if ($r->status !== 'queued')
                            <span class="chip">{{ \App\Models\AdvisorMessage::STATUSES[$r->outcome] ?? 'Could not be answered' }}</span>
                        @endif
                        @if ($r->handoff_reason)
                            <span class="chip chip-info"><x-icon name="forward" />{{ \App\Advisor\Advisor::HANDOFF_LABELS[$r->handoff_reason] ?? $r->handoff_reason }}</span>
                        @endif
                        @if ($r->passed === true)
                            <span class="chip chip-success"><x-icon name="check" />Passed</span>
                        @elseif ($r->passed === false)
                            <span class="chip chip-danger"><x-icon name="x" />Failed</span>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
        @include('pagination', ['paginator' => $results])
    @endif
</section>
@endsection
