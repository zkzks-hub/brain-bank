{{--
    Family summary (B3), phone first: what the company knows about one product family, by heading,
    the eight family questions with their known answers, waiting cards and gaps, and the family's
    open gaps. Review starts a session on this family; Add opens the form (R2), also per question;
    Test asks a customer question (R3), with the family's test questions and their verdicts.
    Worked out live (App\Knowledge\FamilySummary).
--}}
@extends('shell')

@section('title', $family->name)

@section('content')
@php
    $s = $summary;
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $cardsWord = fn (int $n) => number_format($n).' '.($n === 1 ? 'card' : 'cards');
    $desk = \App\Knowledge\FactDesk::canSee(auth()->user(), $company);
@endphp
<a class="back-link" href="{{ route('review.families') }}"><x-icon name="arrow-left" />Families</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $family->name }}</h1>
        <p class="muted measure">What {{ $company->name }} knows about this family: {{ number_format($s['products']) }} {{ $s['products'] === 1 ? 'product' : 'products' }}.</p>
    </div>
</div>

@if (session('status'))
    <p class="alert alert-info" role="status"><x-icon name="info" /><span>{{ session('status') }}</span></p>
@endif

<section class="card stack" aria-labelledby="do">
    <h2 id="do" class="visually-hidden">What you can do</h2>
    @if ($canReview && $s['mine'] > 0)
        <p>Waiting for you here: <strong>{{ $cardsWord($s['mine']) }}</strong>, about {{ $s['mineMinutes'] }} min{{ $s['mine'] > \App\Knowledge\Review::MAX_CARDS ? ' for the first session' : '' }}.</p>
    @elseif ($canReview)
        <p class="muted">Nothing in this family waits for you.</p>
    @endif
    <div class="cluster">
        @if ($canReview && $s['mine'] > 0)
            @if ($onBehalf)
                <a class="btn" href="{{ route('review') }}">Review on the company's behalf<x-icon name="arrow-right" /></a>
            @elseif ($open && $open->catalog_family_id === $family->id)
                <a class="btn" href="{{ route('review.session', $open) }}">Go on with your session<x-icon name="arrow-right" /></a>
            @else
                <form method="post" action="{{ route('review.start') }}">
                    @csrf
                    <input type="hidden" name="family" value="{{ $family->id }}">
                    <button type="submit" class="btn"><x-icon name="cards" />Review<span class="visually-hidden"> {{ $cardsWord($s['mine']) }} of {{ $family->name }}</span></button>
                </form>
            @endif
        @endif
        @if ($canAdd)
            <a @class(['btn', 'btn-secondary' => $canReview && $s['mine'] > 0]) href="{{ route('review.add', $family) }}"><x-icon name="plus" />Add what you know</a>
        @endif
        @if ($canTest)
            <a @class(['btn', 'btn-secondary' => ($canReview && $s['mine'] > 0) || $canAdd]) href="{{ route('review.test', $family) }}"><x-icon name="chat" />Test<span class="visually-hidden"> the advisor on {{ $family->name }}</span></a>
        @endif
    </div>
    @if ($tests !== null && $tests['total'] > 0)
        <p class="hint"><a href="{{ route('review.test', $family) }}">{{ $tests['total'] === 1 ? '1 test question' : number_format($tests['total']).' test questions' }}</a>: {{ $tests['right'] }} right, {{ $tests['incomplete'] }} incomplete, {{ $tests['wrong'] }} wrong{{ $tests['unrated'] ? ', '.$tests['unrated'].' not rated yet' : '' }}.</p>
    @elseif ($tests !== null && ! $canTest)
        <p class="hint"><a href="{{ route('review.test', $family) }}">Test questions</a>: none yet.</p>
    @endif
    @if ($open && $open->catalog_family_id !== $family->id && $canReview && $s['mine'] > 0 && ! $onBehalf)
        <p class="hint">Starting here ends the session you have open.</p>
    @endif
</section>

<section class="stack" aria-labelledby="known">
    <h2 id="known">What we know</h2>
    <div class="tiles tiles-4">
        <div class="tile">
            <span class="tile-label"><x-icon name="facts" />Specifications checked</span>
            <span class="stat-value">{{ number_format($s['specs']['checked']) }}<span class="stat-of"> of {{ number_format($s['specs']['total']) }}</span></span>
            @if ($s['specs']['total'] > 0)
                <x-meter :parts="[
                    ['value' => $s['specs']['checked'], 'label' => 'checked by a person', 'class' => 'meter-a'],
                    ['value' => $s['specs']['total'] - $s['specs']['checked'], 'label' => 'from the sources only', 'class' => 'meter-c'],
                ]" :label="$s['specs']['checked'].' of '.$s['specs']['total'].' specifications checked by a person'" />
            @endif
            <span class="stat-note">{{ $s['specs']['conflicts'] ? $s['specs']['conflicts'].' where sources disagree' : 'Sources agree' }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="book" />Questions answered</span>
            <span class="stat-value">{{ $s['answered'] }}<span class="stat-of"> of {{ count($s['questions']) }}</span></span>
            <span class="stat-note">Answers a colleague found true</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="cards" />Waiting for review</span>
            <span class="stat-value">{{ number_format($s['waiting']) }}</span>
            <span class="stat-note">{{ $s['added'] ? $s['added'].' added by colleagues' : 'Cards for everyone' }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="gap" />Open gaps</span>
            <span class="stat-value">{{ number_format($s['gapTotal']) }}</span>
            <span class="stat-note">What is not covered yet</span>
        </div>
    </div>
    @if ($s['other']['total'] > 0)
        <p class="muted">The sources also say {{ number_format($s['other']['total']) }} {{ $s['other']['total'] === 1 ? 'thing' : 'things' }} about uses, limits and compatibility; a person checked {{ number_format($s['other']['checked']) }}.</p>
    @endif
</section>

<section class="stack" aria-labelledby="questions">
    <div class="stack-sm">
        <h2 id="questions">The family questions</h2>
        <p class="muted measure">What only your team knows about choosing and selling these products. An answer counts once a colleague found it true.</p>
    </div>
    <ol class="list card question-list" role="list">
        @foreach ($s['questions'] as $q)
            <li class="stack-sm" id="q-{{ $q['key'] }}">
                <div class="row row-with-action">
                    <div class="row-main">
                        <span class="row-title">{{ $q['text'] }}</span>
                        <span class="cluster">
                            <span class="chip" title="{{ $topics[$q['topic']] ?? '' }}">{{ $q['topic'] }}<span class="visually-hidden">: {{ $topics[$q['topic']] ?? '' }}</span></span>
                            @if ($q['known'] > 0)
                                <span class="chip chip-success"><x-icon name="check" />{{ $q['known'] === 1 ? '1 answer' : $q['known'].' answers' }}</span>
                            @endif
                            @if ($q['waiting'] > 0)
                                <span class="chip chip-info">{{ $q['waiting'] }} waiting for review</span>
                            @endif
                            @if ($q['gap'] !== null)
                                <span class="chip chip-warning"><x-icon name="gap" />Gap</span>
                            @elseif ($q['known'] === 0 && $q['waiting'] === 0)
                                <span class="chip">{{ $q['drafted'] ? 'No answer yet' : 'Not drafted yet' }}</span>
                            @endif
                        </span>
                    </div>
                    @if ($canAdd)
                        <a class="btn btn-sm btn-secondary" href="{{ route('review.add', [$family, 'question' => $q['key']]) }}"><x-icon name="plus" />Answer<span class="visually-hidden">: {{ $q['text'] }}</span></a>
                    @endif
                </div>
                @if ($q['answers']->isNotEmpty())
                    <ul class="answer-list" role="list" aria-label="Known answers">
                        @foreach ($q['answers'] as $a)
                            <li>
                                {{ $a->final_statement ?: $a->statement }}
                                @if ($a->outcome === 'internal')
                                    <span class="chip"><x-icon name="lock" />Internal</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($q['known'] > $q['answers']->count())
                        <p class="hint">And {{ $q['known'] - $q['answers']->count() }} more.</p>
                    @endif
                @endif
                @if ($q['gap'] !== null)
                    <p class="hint">Missing: {{ $q['gap'] }}</p>
                @endif
            </li>
        @endforeach
    </ol>
</section>

<section class="stack" aria-labelledby="gaps">
    <div class="stack-sm">
        <h2 id="gaps">Gaps</h2>
        <p class="muted">
            @if ($s['gapTotal'] === 0)
                Nothing is missing that Brain Bank can see.
            @else
                {{ collect(\App\Models\Gap::KINDS)->map(fn ($label, $kind) => ($s['gapCounts'][$kind] ?? 0) ? ($label.': '.$s['gapCounts'][$kind]) : null)->filter()->implode('; ') }}.
            @endif
        </p>
    </div>
    @if ($s['gaps']->isNotEmpty())
        <ul class="list card" role="list">
            @foreach ($s['gaps'] as $gap)
                <li class="row-main">
                    <span class="row-title">{{ $gap->kind === 'question' ? \App\Knowledge\Questions::text((string) $gap->question) : (\App\Models\Gap::KINDS[$gap->kind] ?? $gap->kind) }}</span>
                    <span class="row-meta">{{ $gap->detail }}</span>
                </li>
            @endforeach
        </ul>
        @if ($desk && $s['gapTotal'] > $s['gaps']->count())
            <p><a href="{{ route('knowledge.gaps', ['family' => $family->id]) }}">All {{ number_format($s['gapTotal']) }} gaps on the knowledge desk</a></p>
        @endif
    @endif
</section>

@if ($canAdd && $s['texts']->isNotEmpty())
    <section class="stack" aria-labelledby="texts">
        <h2 id="texts">Your texts about this family</h2>
        <ul class="list card" role="list">
            @foreach ($s['texts'] as $text)
                <li class="row row-with-action">
                    <div class="row-main">
                        <a class="row-title" href="{{ route('review.added.show', $text) }}">{{ $text->question ? \App\Knowledge\Questions::text($text->question) : 'About the family' }}</a>
                        <span class="row-meta"><time datetime="{{ $text->created_at->toIso8601String() }}">{{ $text->created_at->format('j M Y, H:i') }}</time>{{ $text->status === 'sent' ? ' · '.$text->sent.' sent' : '' }}</span>
                    </div>
                    @include('review.add._status', ['status' => $text->status])
                </li>
            @endforeach
        </ul>
    </section>
@endif
@endsection
