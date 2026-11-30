{{--
    A pilot's report, made for paper (docs/PILOT.md "Report"): the plan, the decision, the targets,
    each person's work, the family, and what its people said. Final once the pilot has ended; while it
    runs, the results so far. Light on screen and in print; the browser's Print saves it as a PDF.
    CEOs and the Super Admin inside the company.
--}}
@extends('layout')

@section('title', 'Report: '.$pilot->title())

@section('body')
@php
    $state = $results['state'];
    $final = $state === 'ended';
    $f = $results['family'];
    $f['price'] = \App\Billing\Pricing::price($company, (float) $f['cost']); // the company's price, never the cost (docs/BILLING.md)
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
@endphp
<div class="report-bar no-print">
    <a class="back-link" href="{{ route('pilot.show', $pilot->id) }}"><x-icon name="arrow-left" />Back to the pilot</a>
    <p class="hint">To print it or save it as a PDF, use your browser's Print (Ctrl+P, or Cmd+P on a Mac).</p>
</div>
<main id="main" class="report stack">
    <header class="report-head stack-sm">
        <x-brand />
        <p class="eyebrow">{{ $final ? 'Final report' : 'Report so far' }} · {{ $company->name }}</p>
        <h1>{{ $pilot->title() }}</h1>
        <p class="muted">
            @if ($final)
                {{ $pilot->ended_at ? 'Ended early on '.$pilot->ended_at->setTimezone($pilot->timezone)->format('j M Y') : 'Ended on '.$pilot->ends_on->format('j M Y') }}.
            @else
                Running: day {{ number_format($results['day']) }} of {{ number_format($pilot->days()) }}. The results can still change.
            @endif
            Printed {{ $printedAt->format('j M Y, H:i') }}, {{ \App\Knowledge\WeeklyEmails::zoneLabel($pilot->timezone) }} time.
        </p>
    </header>

    <section class="report-section stack-sm" aria-labelledby="r-decision">
        <h2 id="r-decision">Decision</h2>
        @if ($pilot->decision)
            <p class="cluster">@include('pilot._decision_chip', ['decision' => $pilot->decision])<span>{{ \App\Pilot\Decisions::DECISIONS[$pilot->decision][1] ?? '' }}</span></p>
            <p class="added-text">{{ $pilot->decision_reason }}</p>
            <p class="hint">By {{ $pilot->decider?->name ?? 'a former member' }} on {{ $pilot->decided_at?->setTimezone($pilot->timezone)->format('j M Y, H:i') }}.</p>
        @else
            <p>{{ $final ? 'Not taken yet.' : 'Taken once the pilot has ended.' }}</p>
        @endif
        <p><strong>{{ number_format($results['summary']['met']) }} of {{ number_format($results['summary']['total']) }} targets met</strong>{{ $results['summary']['missed'] > 0 ? ', '.number_format($results['summary']['missed']).' missed' : '' }}.
            Feedback from {{ number_format($feedback['answered']) }} of {{ $plural($feedback['people'], 'person', 'people') }}.</p>
    </section>

    <section class="report-section stack-sm" aria-labelledby="r-plan">
        <h2 id="r-plan">The plan</h2>
        <dl class="report-facts">
            <div><dt>Family</dt><dd>{{ $pilot->family?->name ?? 'Family '.$pilot->catalog_family_id }}</dd></div>
            <div><dt>Days</dt><dd>{{ $pilot->starts_on->format('j M Y') }} to {{ $pilot->ends_on->format('j M Y') }} ({{ number_format($pilot->days()) }} days)</dd></div>
            <div><dt>People</dt><dd>{{ $pilot->people->pluck('name')->implode(', ') ?: 'None' }}</dd></div>
            <div><dt>Planned by</dt><dd>{{ $pilot->creator?->name ?? 'A former member' }}</dd></div>
            @if ($pilot->note)
                <div><dt>What the company wanted to learn</dt><dd>{{ $pilot->note }}</dd></div>
            @endif
        </dl>
    </section>

    <section class="report-section stack-sm" aria-labelledby="r-targets">
        <h2 id="r-targets">Targets</h2>
        @include('pilot._targets')
    </section>

    <section class="report-section stack-sm" aria-labelledby="r-people">
        <h2 id="r-people">By person</h2>
        @if ($results['capped'])
            <p class="hint">Only the first {{ number_format(\App\Pilot\Results::MAX_DECISIONS) }} decisions are counted.</p>
        @endif
        @include('pilot._people')
        <p class="hint measure">Only decisions on {{ $pilot->family?->name ?? 'the family' }}'s cards count. Minutes add up the time on each card, skipped and undone ones too. Weeks run from the pilot's first day.</p>
    </section>

    <section class="report-section stack-sm" aria-labelledby="r-family">
        <h2 id="r-family">The family when printed</h2>
        <dl class="report-facts">
            <div><dt>Facts checked</dt><dd>{{ number_format($f['checked']) }} of {{ number_format($f['facts']) }}</dd></div>
            <div><dt>Conflicts settled</dt><dd>{{ number_format($f['settled']) }} of {{ number_format($f['conflicts']) }}</dd></div>
            <div><dt>Cards waiting</dt><dd>{{ number_format($f['waiting']) }}</dd></div>
            <div><dt>Usage of the family so far</dt><dd>${{ number_format($f['price'], 2) }}{{ $f['products'] > 0 ? ' · $'.number_format($f['price'] / $f['products'], 3).' a product' : '' }}{{ $f['checked'] > 0 ? ' · $'.number_format($f['price'] / $f['checked'], 3).' a checked fact' : '' }}</dd></div>
            <div><dt>Test questions by the pilot's people</dt><dd>{{ number_format($results['tests']['asked']) }} asked, {{ number_format($results['tests']['rated']) }} rated, {{ number_format($results['tests']['right']) }} right</dd></div>
        </dl>
    </section>

    <div class="report-section">
        @include('pilot._feedback', ['feedback' => $feedback, 'feedbackStatus' => $feedbackStatus])
    </div>

    <footer class="report-foot hint">Counted from the review work in {{ config('app.name') }} when printed. Days are {{ $company->name }}'s calendar days.</footer>
</main>
@endsection
