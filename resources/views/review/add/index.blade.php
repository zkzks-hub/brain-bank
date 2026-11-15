{{-- Your texts (B5): the latest texts the person added, across families, with their state. --}}
@extends('shell')

@section('title', 'Your texts')

@section('content')
<a class="back-link" href="{{ route('review') }}"><x-icon name="arrow-left" />Review</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Your texts</h1>
        <p class="muted measure">What you added, newest first. To add more, open a family.</p>
    </div>
    <a class="btn btn-secondary" href="{{ route('review.families') }}"><x-icon name="drawers" />Families</a>
</div>

@if ($texts->isEmpty())
    <section class="card empty" aria-labelledby="none">
        <h2 id="none">No texts yet</h2>
        <p class="muted measure">Open a family and press Add what you know.</p>
    </section>
@else
    <ul class="list card" role="list">
        @foreach ($texts as $text)
            <li class="row row-with-action">
                <div class="row-main">
                    <a class="row-title" href="{{ route('review.added.show', $text) }}">{{ $familyNames[$text->catalog_family_id] ?? 'A family that is gone' }}</a>
                    <span class="row-meta">{{ $text->question ? \App\Knowledge\Questions::text($text->question) : 'About the family' }} · <time datetime="{{ $text->created_at->toIso8601String() }}">{{ $text->created_at->format('j M Y, H:i') }}</time>{{ $text->status === 'sent' ? ' · '.$text->sent.' sent' : '' }}</span>
                </div>
                @include('review.add._status', ['status' => $text->status])
            </li>
        @endforeach
    </ul>
@endif
@endsection
