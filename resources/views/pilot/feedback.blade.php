{{--
    A pilot as one of its people sees it (App\Pilot\Feedback): what it is, and at the end three short
    questions with an optional note. Only the pilot's people who still work in the company.
--}}
@extends('shell')

@section('title', 'Your pilot')

@section('content')
@php
    $family = $pilot->family?->name ?? 'a family';
    $answers = [
        'phone' => old('phone', $mine?->phone),
        'ease' => old('ease', $mine?->ease),
        'worth' => old('worth', $mine?->worth),
    ];
@endphp
<div class="page-head">
    <div class="stack-sm">
        <a class="back-link" href="{{ route('review') }}"><x-icon name="arrow-left" />Review</a>
        <h1>Your pilot: {{ $family }}</h1>
        <div class="cluster">
            @include('pilot._state', ['state' => $state])
            <span class="muted">{{ $pilot->starts_on->format('j M') }} to {{ $pilot->ends_on->format('j M Y') }}</span>
        </div>
    </div>
</div>

<section class="card stack-sm" aria-labelledby="what">
    <h2 id="what" class="t-lg">What it is</h2>
    <p class="measure">{{ $company->name }} is trying the review work on {{ $family }} before the next families follow. Review its cards as usual, in short sessions; the plan asks about 10 minutes a week.</p>
    <p class="hint measure">Your CEO sees your time and your decisions on this family's cards during the pilot, and your answers below with your name.</p>
    @if ($state === 'planned' || $state === 'running')
        <p><a class="btn btn-secondary" href="{{ route('review') }}"><x-icon name="cards" />Review cards</a></p>
    @endif
</section>

@switch($status)
    @case('cancelled')
        <p class="alert alert-info"><x-icon name="info" /><span>This pilot was cancelled before it started. Nothing is asked of you.</span></p>
        @break

    @case('waiting')
        <p class="alert alert-info"><x-icon name="calendar" /><span>Three short questions open on {{ $opensOn->format('l j M Y') }}, in the pilot's last {{ \App\Pilot\Feedback::OPEN_DAYS }} days. You are told on the bell.</span></p>
        @break

    @case('decided')
        <section class="card stack-sm" aria-labelledby="decided">
            <h2 id="decided" class="t-lg">The decision</h2>
            <p class="cluster">@include('pilot._decision_chip', ['decision' => $pilot->decision])<span>{{ \App\Pilot\Decisions::DECISIONS[$pilot->decision][1] ?? '' }}</span></p>
            <p class="hint">Taken on {{ $pilot->decided_at?->setTimezone($pilot->timezone)->format('j M Y') }}. The feedback is closed.</p>
            @if ($mine)
                <p class="muted measure">Your answers: Phone: {{ \App\Pilot\Feedback::answer('phone', $mine->phone) }} · Work: {{ \App\Pilot\Feedback::answer('ease', $mine->ease) }} · Worth it: {{ \App\Pilot\Feedback::answer('worth', $mine->worth) }}</p>
            @endif
        </section>
        @break

    @default
        @if ($errors->any())
            <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('feedback') ?: 'Answer the questions marked below.' }}</span></p>
        @endif
        <form class="card stack" method="post" action="{{ route('pilot.feedback.save', $pilot->id) }}" novalidate aria-labelledby="questions">
            @csrf
            <div class="stack-sm">
                <h2 id="questions" class="t-lg">{{ $mine ? 'Your answers' : 'How did it go?' }}</h2>
                <p class="hint measure">{{ $mine ? 'You can change them until the decision is taken.' : 'Three short questions. You can change your answers until the decision is taken.' }}</p>
            </div>
            @foreach (\App\Pilot\Feedback::QUESTIONS as $key => [$question, $options])
                @php $error = $errors->first($key); @endphp
                <fieldset class="choice-list" @if ($error) aria-describedby="q-{{ $key }}-error" @endif>
                    <legend class="label">{{ $question }}</legend>
                    @foreach ($options as $value => $words)
                        <label class="choice"><input type="radio" name="{{ $key }}" value="{{ $value }}" required @checked($answers[$key] === $value) @if ($error) aria-invalid="true" @endif>{{ $words }}</label>
                    @endforeach
                    @if ($error)
                        <p class="field-error" id="q-{{ $key }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                    @endif
                </fieldset>
            @endforeach
            <x-field name="note" label="What got in the way, or what would make it better?" type="textarea" :value="$mine?->note"
                :maxlength="\App\Pilot\Feedback::NOTE_MAX" hint="Up to {{ number_format(\App\Pilot\Feedback::NOTE_MAX) }} characters." />
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><x-icon name="check" />{{ $mine ? 'Save my answers' : 'Send my answers' }}</button>
            </div>
        </form>
@endswitch
@endsection
