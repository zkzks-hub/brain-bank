{{--
    Test questions (B6), phone first: the person's own questions, or everyone's in the company,
    newest first, with their verdicts. The Super Admin sees everyone's.
--}}
@extends('shell')

@section('title', 'Test questions')

@section('content')
<a class="back-link" href="{{ route('review') }}"><x-icon name="arrow-left" />Review</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Test questions</h1>
        <p class="muted measure">Customer questions asked to test what the advisor would answer, and how each answer was rated. To ask one, open a family and choose Test.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-secondary" href="{{ route('review.families') }}"><x-icon name="drawers" />Families</a>
    </div>
</div>

@if ($canTest)
    <nav class="subnav" aria-label="Whose questions">
        <a href="{{ route('review.tests') }}" @if ($who === 'mine') aria-current="page" @endif>Yours</a>
        <a href="{{ route('review.tests', ['who' => 'all']) }}" @if ($who === 'all') aria-current="page" @endif>Everyone's</a>
    </nav>
@endif

@if ($questions->isEmpty())
    <div class="card empty">
        <p class="muted">{{ $who === 'mine' ? 'You have not asked a test question yet.' : 'Nobody in '.$company->name.' has asked a test question yet.' }}</p>
    </div>
@else
    <ul class="list card" role="list">
        @foreach ($questions as $q)
            <li class="row row-with-action">
                <div class="row-main">
                    <a class="row-title" href="{{ route('review.tests.show', $q->id) }}">{{ $q->question }}</a>
                    <span class="row-meta">{{ $familyNames[$q->catalog_family_id] ?? 'A family no longer listed' }}{{ $who === 'all' ? ' · '.($askers[$q->asked_by] ?? 'A former colleague') : '' }} · <time datetime="{{ $q->created_at->toIso8601String() }}">{{ $q->created_at->format('j M Y') }}</time></span>
                </div>
                @include('review.test._state', ['status' => $q->lastRun?->status, 'rating' => $q->rating])
            </li>
        @endforeach
    </ul>
    @if ($questions->count() >= \App\Http\Controllers\Review\TestController::LIST_MAX)
        <p class="hint">The newest {{ \App\Http\Controllers\Review\TestController::LIST_MAX }} are shown. Each family's page lists its own.</p>
    @endif
@endif
@endsection
