{{--
    The website advisor (S11 part 1, plan A14; docs/ADVISOR.md): whether it answers, today's use against the
    daily limits, the last 30 days, a reference lookup, and the conversations (all, handed to a colleague, sent an
    enquiry through the site's form, rated not helpful).
--}}
@extends('shell')

@section('title', 'Website advisor')

@section('content')
@php
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
    $share = fn (int $part, int $whole) => $whole > 0 ? (int) round(100 * $part / $whole).'%' : '–';
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Website advisor</h1>
        <p class="muted measure">The advisor answers visitors on {{ $company->name }}'s website from the public copy only: what the signed publish batches put there. Every sentence must rest on a published fact; when nothing does, or when a visitor asks for a price, a quote, a design or a person, it offers your team instead.</p>
    </div>
</div>

@include('advisor._subnav', ['here' => 'index'])

@if ($conversations === null)
    @include('advisor._unreachable')
@else
    @if (! $settings['enabled'])
        <p class="alert alert-info" role="status"><x-icon name="info" /><span>The advisor is off: the site does not show it.
            @if ($canChange) Switch it on in <a href="{{ route('advisor.settings') }}">Settings</a>. @else A CEO of {{ $company->name }} switches it on. @endif</span></p>
    @endif
    @if (! $stats || (int) $stats->facts === 0)
        <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>Nothing is in the public copy yet, so the advisor has nothing to answer from. Facts get there through <a href="{{ route('publish') }}">Publish</a>.</span></p>
    @endif

    <section class="tiles tiles-4" aria-label="Today">
        <div class="tile">
            <span class="tile-label"><x-icon name="chat" />Questions today</span>
            <span class="stat-value">{{ number_format($numbers['today']['turns']) }}</span>
            <span class="row-meta">of {{ number_format($settings['daily_turns']) }} a day · {{ $plural($numbers['today']['conversations'], 'conversation', 'conversations') }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="wallet" />Spend today</span>
            <span class="stat-value">${{ number_format($numbers['today']['spend'], 2) }}</span>
            <span class="row-meta">of {{ \App\Advisor\Settings::shown('daily_spend', $settings['daily_spend']) }} a day</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="check-circle" />Answered, last {{ \App\Advisor\Records::DAYS }} days</span>
            <span class="stat-value">{{ $share($numbers['answered'], $numbers['questions']) }}</span>
            <span class="row-meta">{{ $plural($numbers['questions'], 'question', 'questions') }} · {{ number_format($numbers['unanswered']) }} not answered · {{ number_format($numbers['failed']) }} failed</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="forward" />Handed to a colleague</span>
            <span class="stat-value">{{ number_format($numbers['handoffs']) }}</span>
            <span class="row-meta">of {{ $plural($numbers['conversations'], 'conversation', 'conversations') }} · {{ number_format($numbers['leads']) }} sent an enquiry · {{ number_format($numbers['up']) }} helpful, {{ number_format($numbers['down']) }} not</span>
        </div>
    </section>

    <section class="stack" aria-labelledby="list">
        <div class="card-head">
            <h2 id="list">Conversations</h2>
            <nav class="cluster" aria-label="Show">
                @foreach (\App\Advisor\Records::FILTERS as $key => $label)
                    <a @class(['btn', 'btn-sm', 'btn-secondary' => $filter === $key, 'btn-ghost' => $filter !== $key]) href="{{ route('advisor', $key === 'all' ? [] : ['show' => $key]) }}" @if ($filter === $key) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            </nav>
        </div>
        <form class="card filters" method="get" action="{{ route('advisor') }}" role="search" aria-label="Find a reference">
            <div class="field">
                <label class="label" for="a-ref">Find a reference</label>
                <input class="input" type="search" id="a-ref" name="ref" value="{{ $refMissing ?? '' }}" maxlength="30" placeholder="W-1042" aria-describedby="a-ref-hint{{ $refMissing !== null ? ' a-ref-error' : '' }}" @if ($refMissing !== null) aria-invalid="true" @endif>
                <p class="hint" id="a-ref-hint">The reference at the top of an enquiry that came through the website chat.</p>
                @if ($refMissing !== null)
                    <p class="field-error" id="a-ref-error"><x-icon name="alert-circle" />No conversation of {{ $company->name }} has the reference {{ $refMissing }}. It may have been deleted after its retention time.</p>
                @endif
            </div>
            <div class="cluster">
                <button type="submit" class="btn btn-secondary"><x-icon name="search" />Find</button>
            </div>
        </form>
        @if ($conversations->isEmpty())
            <div class="card empty"><p class="muted">{{ $filter === 'all' ? 'No conversation yet. They appear here once a visitor asks a question.' : 'No conversation matches.' }}</p></div>
        @else
            <ul class="list card" aria-label="Conversations, newest first">
                @foreach ($conversations as $c)
                    <li class="row advisor-row">
                        <div class="row-main">
                            <a class="row-title" href="{{ route('advisor.show', $c->id) }}">{{ \Illuminate\Support\Str::limit($first[$c->id] ?? 'Conversation '.$c->id, 120) }}</a>
                            <span class="row-meta">
                                <time datetime="{{ $c->started_at->toIso8601String() }}">{{ $c->started_at->format('j M Y, H:i') }}</time> UTC
                                · {{ $plural($c->turns, 'question', 'questions') }}
                                @if ($c->families) · {{ implode(', ', $c->families) }} @endif
                                @if ($c->page) · {{ \Illuminate\Support\Str::limit(preg_replace('#^https?://#', '', $c->page), 60) }} @endif
                            </span>
                        </div>
                        <span class="cluster">
                            @if ($c->lead_at)
                                <span class="chip chip-success"><x-icon name="check-circle" />Enquiry sent</span>
                            @endif
                            @if ($c->handoff_reason)
                                <span class="chip chip-info"><x-icon name="forward" />{{ \App\Advisor\Advisor::HANDOFF_LABELS[$c->handoff_reason] ?? $c->handoff_reason }}</span>
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @include('pagination', ['paginator' => $conversations])
        @endif
        <p class="hint measure">Conversations that did not become an enquiry are deleted {{ $plural($settings['retention_days'], 'day', 'days') }} after their last question. Visitors are not named: the advisor keeps their questions and the page address without its query.</p>
    </section>
@endif
@endsection
