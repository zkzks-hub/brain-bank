{{-- What waits for the reader in the review app (S7): the open session, or the cards waiting for them. Needs $review (Review::open + Review::suggestions). --}}
<section class="card stack" aria-labelledby="for-me">
    @if ($review['open'])
        <h2 id="for-me">Your review session is still open</h2>
        <p class="muted">{{ $review['open']->decided }} {{ $review['open']->decided === 1 ? 'card' : 'cards' }} so far. Go on where you stopped.</p>
        <div><a class="btn" href="{{ route('review.session', $review['open']) }}">Go on<x-icon name="arrow-right" /></a></div>
    @elseif ($review['total'] > 0)
        <h2 id="for-me">Waiting for you: {{ number_format($review['total']) }} {{ $review['total'] === 1 ? 'card' : 'cards' }}</h2>
        <p class="muted">About {{ $review['minutes'] }} min in all. A session takes at most {{ \App\Knowledge\Review::MAX_SECONDS / 60 }} minutes.</p>
        <div><a class="btn" href="{{ route('review') }}">Start reviewing<x-icon name="arrow-right" /></a></div>
    @else
        <h2 id="for-me">Nothing waits for you</h2>
        <p class="muted">New review cards appear in <a href="{{ route('review') }}">Review</a> when they reach you.</p>
    @endif
</section>
