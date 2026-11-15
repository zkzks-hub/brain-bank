{{--
    The review app's home (B2), phone first: what waits for me, up to three families to start with
    (conflicts first, then the most cards), each with a time estimate and one button, my latest
    texts (R2) and test questions (R3), and my week.
    On the company's behalf (Super Admin, platform team): one form, with the reason asked once.
--}}
@extends('shell')

@section('title', 'Review')

@section('content')
@php
    $total = $suggestions['total'];
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $cardsWord = fn (int $n) => number_format($n).' '.($n === 1 ? 'card' : 'cards');
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Review</h1>
        @if ($canReview)
            <p class="muted measure">Short sessions: at most {{ \App\Knowledge\Review::MAX_CARDS }} cards or {{ \App\Knowledge\Review::MAX_SECONDS / 60 }} minutes. Stop whenever you like; what you skip waits for later.</p>
        @elseif ($canAdd)
            <p class="muted measure">Add what you know about the product families. A colleague reviews each statement before it counts.</p>
        @else
            <p class="muted measure">Test what the advisor would answer: ask a customer question about a product family and rate the answer.</p>
        @endif
    </div>
</div>

@if ($open)
    <section class="card stack" aria-labelledby="going">
        <h2 id="going">Your session is still open</h2>
        <p class="muted">{{ $cardsWord($open->decided) }} so far{{ $open->family ? ' in '.$open->family->name : '' }}, about {{ max(1, $open->minutes()) }} min.</p>
        <div class="cluster">
            <a class="btn" href="{{ route('review.session', $open) }}">Go on<x-icon name="arrow-right" /></a>
            <form method="post" action="{{ route('review.end', $open) }}">
                @csrf
                <button type="submit" class="btn btn-secondary">End it</button>
            </form>
        </div>
    </section>
@endif

@if (! $canReview)
    <section class="card stack" aria-labelledby="add">
        <h2 id="add">{{ $canAdd ? 'Add what you know' : 'Test the advisor' }}</h2>
        <p class="muted measure">{{ $canAdd ? 'Pick a family, see what is known and what is missing, and write what you know in your own words.' : 'Pick a family, see what is known, and ask a question a customer asked you.' }}</p>
        <div><a class="btn" href="{{ route('review.families') }}"><x-icon name="drawers" />Choose a family<x-icon name="arrow-right" /></a></div>
    </section>
@elseif ($total === 0)
    <section class="card empty" aria-labelledby="nothing">
        <svg class="empty-art" viewBox="0 0 120 96" aria-hidden="true" focusable="false">
            <rect class="drawer" x="14" y="8" width="92" height="38" rx="8"/>
            <rect class="drawer" x="14" y="50" width="92" height="38" rx="8"/>
            <rect class="pull" x="48" y="25" width="24" height="4" rx="2"/>
            <rect class="pull pull-kept" x="48" y="67" width="24" height="4" rx="2"/>
        </svg>
        <h2 id="nothing">Nothing waits for you</h2>
        <p class="muted measure">New cards come when the sources of a product family are read again, or when someone forwards a card to you.</p>
    </section>
@elseif ($onBehalf)
    <form class="card stack" method="post" action="{{ route('review.start') }}" aria-labelledby="start">
        @csrf
        <div class="stack-sm">
            <h2 id="start">Waiting: {{ $cardsWord($total) }}, about {{ $suggestions['minutes'] }} min</h2>
            <p class="alert alert-info"><x-icon name="info" /><span>You review on {{ $company->name }}'s behalf. Your decisions say so, with the reason you give here.</span></p>
        </div>
        <fieldset class="choice-list">
            <legend class="label">What to review</legend>
            <label class="choice"><input type="radio" name="family" value="" @checked(old('family', '') === '')>Everything waiting ({{ $cardsWord($total) }})</label>
            @foreach ($suggestions['families'] as $s)
                <label class="choice"><input type="radio" name="family" value="{{ $s['family']->id }}" @checked((string) old('family') === (string) $s['family']->id)>{{ $s['family']->name }}: {{ $cardsWord($s['cards']) }}, about {{ $s['minutes'] }} min</label>
            @endforeach
        </fieldset>
        <x-field name="reason" type="textarea" label="Why you review for the company" :required="true" :maxlength="\App\Knowledge\Review::BEHALF_MAX"
            hint="For example: the team asked me to clear the conflicts before the pilot." />
        <div><button type="submit" class="btn">Start a session<x-icon name="arrow-right" /></button></div>
    </form>
@else
    <section class="card stack" aria-labelledby="waiting">
        <div class="stack-sm">
            <h2 id="waiting">Waiting for you: {{ $cardsWord($total) }}</h2>
            <p class="muted">About {{ $suggestions['minutes'] }} min in all{{ $total > \App\Knowledge\Review::MAX_CARDS ? ', so a few sessions' : '' }}.</p>
        </div>
        <form method="post" action="{{ route('review.start') }}">
            @csrf
            <button type="submit" class="btn">Start with the first cards<x-icon name="arrow-right" /></button>
        </form>
    </section>

    @if ($suggestions['families']->count() > 1 || ($suggestions['families']->count() === 1 && $suggestions['families'][0]['cards'] < $total))
        <section class="stack" aria-labelledby="suggested">
            <h2 id="suggested">Or pick a family</h2>
            <ul class="list card">
                @foreach ($suggestions['families'] as $s)
                    <li class="row row-with-action">
                        <div class="row-main">
                            <a class="row-title" href="{{ route('review.families.show', $s['family']) }}">{{ $s['family']->name }}</a>
                            <span class="row-meta">{{ $cardsWord($s['cards']) }}, about {{ $s['minutes'] }} min{{ $s['conflicts'] ? ' · '.$s['conflicts'].' where sources disagree' : '' }}</span>
                            <span class="cluster">
                                @foreach ($s['topics'] as $topic)
                                    <span class="chip" title="{{ $topics[$topic] ?? '' }}">{{ $topic }}<span class="visually-hidden">: {{ $topics[$topic] ?? '' }}</span></span>
                                @endforeach
                            </span>
                        </div>
                        <form method="post" action="{{ route('review.start') }}">
                            @csrf
                            <input type="hidden" name="family" value="{{ $s['family']->id }}">
                            <button type="submit" class="btn btn-secondary">Start<span class="visually-hidden"> with {{ $s['family']->name }}</span></button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@endif

@if ($work && ($work['mine'] > 0 || $work['open'] > 0))
    <section class="card stack-sm" aria-labelledby="work">
        <h2 id="work">Tasks</h2>
        <p class="muted">{{ $work['mine'] > 0 ? number_format($work['mine']).' with you' : 'Nothing with you' }} · {{ number_format($work['open']) }} on the open board for you to claim.</p>
        <div><a class="btn btn-secondary" href="{{ route('board') }}"><x-icon name="board" />Open the board<x-icon name="arrow-right" /></a></div>
    </section>
@endif

<section class="stack" aria-labelledby="families">
    <div class="row">
        <h2 id="families">Families</h2>
        <a class="btn btn-secondary btn-sm" href="{{ route('review.families') }}">All families<x-icon name="arrow-right" /></a>
    </div>
    <p class="muted measure">What the company knows about each family, its gaps{{ $canAdd ? ', and Add' : '' }}.</p>
    @if ($canAdd && $texts->isNotEmpty())
        <ul class="list card" role="list" aria-label="Your latest texts">
            @foreach ($texts as $text)
                <li class="row row-with-action">
                    <div class="row-main">
                        <a class="row-title" href="{{ route('review.added.show', $text) }}">{{ $text->question ? \App\Knowledge\Questions::text($text->question) : 'About the family' }}</a>
                        <span class="row-meta"><time datetime="{{ $text->created_at->toIso8601String() }}">{{ $text->created_at->format('j M, H:i') }}</time></span>
                    </div>
                    @include('review.add._status', ['status' => $text->status])
                </li>
            @endforeach
        </ul>
        <p><a href="{{ route('review.added') }}">All your texts</a></p>
    @endif
</section>

@if ($seesTests)
<section class="stack" aria-labelledby="tests">
    <div class="row">
        <h2 id="tests">Test the advisor</h2>
        <a class="btn btn-secondary btn-sm" href="{{ route('review.tests', $canTest ? [] : ['who' => 'all']) }}">{{ $canTest ? 'Your questions' : 'Test questions' }}<x-icon name="arrow-right" /></a>
    </div>
    <p class="muted measure">{{ $canTest ? 'Ask a real customer question on a family\'s page (Test) and rate the answer. Each question stays in the test set the advisor must pass.' : 'The customer questions the company\'s people asked to test the advisor, and how each answer was rated.' }}</p>
    @if ($tests->isNotEmpty())
        <ul class="list card" role="list" aria-label="Your latest test questions">
            @foreach ($tests as $q)
                <li class="row row-with-action">
                    <div class="row-main">
                        <a class="row-title" href="{{ route('review.tests.show', $q->id) }}">{{ $q->question }}</a>
                        <span class="row-meta"><time datetime="{{ $q->created_at->toIso8601String() }}">{{ $q->created_at->format('j M, H:i') }}</time></span>
                    </div>
                    @include('review.test._state', ['status' => $q->lastRun?->status, 'rating' => $q->rating])
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endif

@if ($canReview)
<section class="stack" aria-labelledby="week">
    <h2 id="week">This week</h2>
    <div class="tiles">
        <div class="tile"><span class="tile-label"><x-icon name="clock" />Sessions</span><span class="stat-value">{{ $week['sessions'] }}</span></div>
        <div class="tile"><span class="tile-label"><x-icon name="clock" />Minutes</span><span class="stat-value">{{ $week['minutes'] }}</span></div>
        <div class="tile tile-wide"><span class="tile-label"><x-icon name="cards" />Cards decided</span><span class="stat-value">{{ $week['decided'] }}</span><span class="stat-note">Skips not counted</span></div>
    </div>
</section>
@endif
@endsection
