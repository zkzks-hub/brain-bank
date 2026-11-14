{{-- End of a review session: what was decided and the points it earned. No streaks, no pressure. --}}
@extends('layout')

@section('title', 'Session done')

@section('body')
@php
    $labels = ['approve' => 'Approved', 'correct' => 'Corrected', 'skip' => 'Skipped', 'forward' => 'Forwarded', 'internal' => 'Kept internal'];
@endphp
<div class="focus">
    <main id="main" class="focus-main focus-main--centred">
        <section class="card summary stack-lg" aria-labelledby="done">
            <span class="summary-mark"><x-icon name="check-circle" /></span>
            <div class="stack-sm">
                <h1 id="done">Session done</h1>
                <p class="muted">You decided {{ $count }} of {{ $count }} cards.</p>
            </div>
            <dl class="summary-counts">
                @foreach ($labels as $action => $label)
                    <div><dt>{{ $label }}</dt><dd>{{ $counts[$action] }}</dd></div>
                @endforeach
            </dl>
            <div class="stack-sm">
                <p><span class="chip chip-brass"><x-icon name="award" />+{{ $points }} {{ $points === 1 ? 'point' : 'points' }}</span></p>
                @if ($pending)
                    <p class="muted">{{ $pending }} more once your {{ $counts['correct'] === 1 ? 'correction is' : 'corrections are' }} accepted.</p>
                @endif
            </div>
            <div class="cluster">
                <a class="btn" href="{{ url('/') }}">Back to the dashboard</a>
                <form method="post" action="{{ route('review.restart') }}">
                    @csrf
                    <button type="submit" class="btn btn-secondary"><x-icon name="undo" />Review the sample again</button>
                </form>
            </div>
        </section>
    </main>
</div>
@endsection
