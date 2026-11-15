@extends('shell')

@section('title', 'Dashboard')

@section('content')
@if (! $sample && $review)
    <div class="page-head">
        <h1>Dashboard</h1>
    </div>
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
@elseif (! $sample)
    <div class="page-head">
        <h1>Dashboard</h1>
    </div>
    <section class="card empty">
        <svg class="empty-art" viewBox="0 0 120 96" aria-hidden="true" focusable="false">
            <rect class="drawer" x="14" y="8" width="92" height="38" rx="8"/>
            <rect class="drawer" x="14" y="50" width="92" height="38" rx="8"/>
            <rect class="pull" x="48" y="25" width="24" height="4" rx="2"/>
            <rect class="pull pull-kept" x="48" y="67" width="24" height="4" rx="2"/>
        </svg>
        <h2>Nothing here yet</h2>
        <p class="muted measure">Cards and figures appear here once your company's knowledge is set up.</p>
    </section>
@else
    <div class="page-head">
        <div class="stack-sm">
            <h1>Dashboard</h1>
            <p class="muted">{{ $period }}</p>
        </div>
        <a class="btn" href="{{ route('platform.companies') }}">Open a company to review<x-icon name="arrow-right" /></a>
    </div>

    <p class="alert alert-info"><x-icon name="info" /><span><strong>Sample numbers.</strong> This screen is a prototype for approval. Real figures arrive with the knowledge pipeline.</span></p>

    <section aria-labelledby="totals" class="tiles">
        <h2 id="totals" class="visually-hidden">This week in numbers</h2>
        <a class="tile" href="{{ route('platform.companies') }}">
            <span class="tile-label"><x-icon name="cards" />Cards waiting</span>
            <span class="stat-value">{{ $stats['waiting'] }}</span>
            <span class="stat-note">Across {{ count($topics) }} topics</span>
        </a>
        <a class="tile" href="#conflicts">
            <span class="tile-label"><x-icon name="scale" />Conflicts</span>
            <span class="stat-value">{{ $stats['conflicts'] }}</span>
            <span class="stat-note">Sources that disagree</span>
        </a>
        <a class="tile" href="#activity">
            <span class="tile-label"><x-icon name="clock" />Sessions</span>
            <span class="stat-value">{{ $stats['sessions'] }}</span>
            <span class="stat-note">{{ $stats['sessions_change'] }}, {{ $stats['people'] }} people</span>
        </a>
        <div class="tile">
            <span class="tile-label"><x-icon name="alert-triangle" />Failed jobs</span>
            <span class="stat-value">{{ $stats['failed_jobs'] }}</span>
            <span><span class="chip chip-danger"><x-icon name="alert-circle" />Needs a look</span></span>
        </div>
        <div class="tile tile-wide">
            <span class="tile-label"><x-icon name="wallet" />Spend this month</span>
            <span class="stat-value"><span class="stat-unit">$</span>{{ number_format($stats['spend'], 2) }}</span>
            <x-meter :parts="[
                ['value' => (int) round($stats['spend'] * 100), 'label' => 'cents spent', 'class' => 'meter-a'],
                ['value' => (int) round(($stats['budget'] - $stats['spend']) * 100), 'label' => 'cents left', 'class' => 'meter-c'],
            ]" :label="'$'.number_format($stats['spend'], 2).' of a $'.$stats['budget'].' budget'" />
            <span class="stat-note">of a ${{ $stats['budget'] }} budget, all providers</span>
        </div>
    </section>

    <div class="dash-grid">
        <div class="dash-col">
            <section class="card stack order-1" aria-labelledby="coverage">
                <div class="card-head">
                    <h2 id="coverage">Coverage by family</h2>
                    <ul class="legend">
                        <li><span class="key key-a"></span>Approved</li>
                        <li><span class="key key-b"></span>In review</li>
                        <li><span class="key key-c"></span>Gaps</li>
                    </ul>
                </div>
                <ul class="list">
                    @foreach ($families as $family)
                        @php($total = $family['approved'] + $family['review'] + $family['gaps'])
                        <li class="stack-sm">
                            <div class="row">
                                <span class="row-title">{{ $family['name'] }}
                                    @if ($family['pilot'])<span class="chip chip-info">Pilot</span>@endif
                                </span>
                                <span class="row-num">{{ $total ? round(100 * $family['approved'] / $total).'%' : '' }}</span>
                            </div>
                            <x-meter :parts="[
                                ['value' => $family['approved'], 'label' => 'approved', 'class' => 'meter-a'],
                                ['value' => $family['review'], 'label' => 'in review', 'class' => 'meter-b'],
                                ['value' => $family['gaps'], 'label' => 'gaps', 'class' => 'meter-c'],
                            ]" :label="$total ? null : 'Not started'" />
                            <p class="row-meta">
                                @if ($total)
                                    {{ $family['approved'] }} approved, {{ $family['review'] }} in review, {{ $family['gaps'] }} gaps
                                @else
                                    Not started
                                @endif
                            </p>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="card stack order-4" aria-labelledby="activity">
                <h2 id="activity">Recent activity</h2>
                <ul class="list">
                    @foreach ($activity as $event)
                        <li class="event">
                            @if (isset($event['icon']))
                                <span class="avatar avatar-system" aria-hidden="true"><x-icon :name="$event['icon']" /></span>
                            @else
                                <span class="avatar" aria-hidden="true">{{ $event['initials'] }}</span>
                            @endif
                            <div class="row-main">
                                <p><strong>{{ $event['who'] }}</strong> {{ $event['what'] }}</p>
                                <p class="row-meta">{{ $event['where'] }} · {{ $event['when'] }}</p>
                                @isset($event['chip'])
                                    <p><span class="chip chip-{{ $event['chip'][0] }}"><x-icon :name="$event['chip'][1]" />{{ $event['chip'][2] }}</span></p>
                                @endisset
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        </div>

        <div class="dash-col">
            <section class="card stack order-2" aria-labelledby="by-topic">
                <div class="card-head">
                    <h2 id="by-topic">Cards waiting by topic</h2>
                    <a class="btn btn-ghost btn-sm" href="{{ route('platform.companies') }}">Review</a>
                </div>
                <ul class="list">
                    @foreach ($topics as $topic)
                        <li class="row">
                            <div class="row-main">
                                <span class="row-title">{{ $topic['name'] }}</span>
                                <span class="row-meta">{{ $topic['department'] }}</span>
                            </div>
                            <span class="row-num">{{ $topic['count'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>

            <section class="card stack order-3" aria-labelledby="conflicts">
                <div class="card-head">
                    <h2 id="conflicts">Conflicts</h2>
                    <span class="chip chip-warning"><x-icon name="scale" />{{ $stats['conflicts'] }} open</span>
                </div>
                <ul class="list">
                    @foreach ($conflicts as $conflict)
                        <li class="stack-sm">
                            <span class="row-title">{{ $conflict['what'] }}</span>
                            <div class="versus">
                                <span><b>{{ $conflict['a'] }}</b> {{ $conflict['a_source'] }}</span>
                                <span class="versus-or">or</span>
                                <span><b>{{ $conflict['b'] }}</b> {{ $conflict['b_source'] }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
                <a class="btn btn-secondary btn-sm" href="{{ route('platform.companies') }}">Resolve in a review<x-icon name="arrow-right" /></a>
            </section>
        </div>
    </div>
@endif
@endsection
