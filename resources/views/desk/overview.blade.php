{{--
    The CEO desk's Overview (system plan 6.2; docs/DESK.md), the home of the company's CEOs and of the
    Super Admin inside a company: coverage by family, activity by department and by person, cards
    waiting per person, what went public, and tasks. App\Desk\Overview works the numbers out.
--}}
@extends('shell')

@section('title', 'Dashboard')

@section('content')
@php
    $cov = $overview['coverage'];
    $act = $overview['activity'];
    $wait = $overview['waiting'];
    $pub = $overview['public'];
    $tasks = $overview['tasks'];
    $percent = fn (int $part, int $whole) => $whole > 0 ? (int) floor(100 * $part / $whole).'%' : '';
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
    $ago = fn ($date) => $date->diffForHumans(['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
    $look = $tasks['flagged'] + $tasks['escalated'];
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Dashboard</h1>
        <p class="muted measure">How the knowledge of {{ $company->name }} stands now, and what happened in the last {{ \App\Desk\Overview::DAYS }} days
            (<time datetime="{{ $overview['from']->toIso8601String() }}">{{ $overview['from']->format('j M') }}</time> to <time datetime="{{ $overview['to']->toIso8601String() }}">{{ $overview['to']->format('j M Y') }}</time>).</p>
    </div>
</div>

@if ($review)
    @include('desk._for-me')
@endif

<section class="tiles tiles-4" aria-labelledby="now">
    <h2 id="now" class="visually-hidden">Now in numbers</h2>
    <a class="tile" href="{{ route('knowledge.queue') }}">
        <span class="tile-label"><x-icon name="cards" />Cards waiting</span>
        <span class="stat-value">{{ number_format($cov['totals']['waiting']) }}</span>
        <span class="row-meta">{{ $plural($cov['totals']['conflicts'], 'conflict', 'conflicts') }} between sources</span>
    </a>
    <a class="tile" href="{{ route('knowledge.facts') }}">
        <span class="tile-label"><x-icon name="check-circle" />Facts checked</span>
        <span class="stat-value">{{ $percent($cov['totals']['checked'], $cov['totals']['facts']) ?: '0' }}</span>
        <span class="row-meta">{{ number_format($cov['totals']['checked']) }} of {{ number_format($cov['totals']['facts']) }} approved or corrected</span>
    </a>
    <a class="tile" href="{{ route('publish.preview') }}">
        <span class="tile-label"><x-icon name="globe" />Public now</span>
        <span class="stat-value">{{ $pub['stats'] ? number_format($pub['stats']->facts) : ($pub['stats'] === false ? '0' : '?') }}</span>
        <span class="row-meta">{{ $pub['stats'] ? 'facts on '.$plural((int) $pub['stats']->entities, 'product', 'products') : ($pub['stats'] === false ? 'nothing published yet' : 'the public database cannot be reached') }}</span>
    </a>
    <a class="tile" href="{{ route('tasks', $look > 0 ? ['flag' => $tasks['flagged'] > 0 ? 'flagged' : 'escalated'] : []) }}">
        <span class="tile-label"><x-icon name="tasks" />Tasks needing a look</span>
        <span class="stat-value">{{ number_format($look) }}</span>
        <span class="row-meta">{{ number_format($tasks['flagged']) }} waiting too long, {{ number_format($tasks['escalated']) }} forwarded twice</span>
    </a>
</section>

<div class="dash-grid">
    <div class="dash-col">
        <section class="card stack order-1" aria-labelledby="coverage">
            <div class="card-head">
                <h2 id="coverage">Coverage by family</h2>
                <ul class="legend">
                    <li><span class="key key-a"></span>Checked</li>
                    <li><span class="key key-b"></span>Conflicts</li>
                    <li><span class="key key-c"></span>To check</li>
                </ul>
            </div>
            @if ($cov['families']->isEmpty())
                <p class="muted">No product family has an export from the site yet. Coverage appears once the catalog is in.</p>
            @else
                <ul class="list">
                    @foreach ($cov['families'] as $row)
                        @php $rest = max(0, $row['facts'] - $row['checked'] - $row['conflicts']); @endphp
                        <li class="stack-sm">
                            <div class="row">
                                <a class="row-title" href="{{ route('knowledge.families.show', $row['family']->id) }}">{{ $row['family']->name }}</a>
                                <span class="row-num">{{ $percent($row['checked'], $row['facts']) }}</span>
                            </div>
                            <x-meter :parts="[
                                ['value' => $row['checked'], 'label' => 'checked', 'class' => 'meter-a'],
                                ['value' => $row['conflicts'], 'label' => 'conflicts', 'class' => 'meter-b'],
                                ['value' => $rest, 'label' => 'to check', 'class' => 'meter-c'],
                            ]" :label="$row['facts'] ? $row['family']->name.': '.number_format($row['checked']).' of '.number_format($row['facts']).' facts checked, '.number_format($row['conflicts']).' conflicts' : $row['family']->name.': no facts yet'" />
                            <p class="row-meta">
                                {{ $plural($row['products'], 'product', 'products') }} · {{ number_format($row['checked']) }} of {{ $plural($row['facts'], 'fact', 'facts') }} checked
                                · {{ $plural($row['waiting'], 'card', 'cards') }} waiting · {{ $plural($row['gaps'], 'open gap', 'open gaps') }}
                            </p>
                        </li>
                    @endforeach
                </ul>
                @if ($cov['more'] > 0)
                    <p class="muted">{{ $plural($cov['more'], 'more family', 'more families') }}: <a href="{{ route('knowledge.families') }}">see every family</a>.</p>
                @endif
            @endif
        </section>

        <section class="card stack order-4" aria-labelledby="activity">
            <div class="card-head">
                <h2 id="activity">Activity, last {{ \App\Desk\Overview::DAYS }} days</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('activity.summary') }}">Weekly summary</a>
            </div>
            @if ($act['totals']['people'] === 0)
                <p class="muted">Nobody decided a review card in the last {{ \App\Desk\Overview::DAYS }} days.</p>
            @else
                <p class="muted">{{ $plural($act['totals']['people'], 'person', 'people') }} of {{ $plural($act['totals']['members'], 'active account', 'active accounts') }} decided {{ $plural($act['totals']['decided'], 'card', 'cards') }} in {{ $plural($act['totals']['sessions'], 'session', 'sessions') }} ({{ $plural($act['totals']['minutes'], 'minute', 'minutes') }}).</p>
                <h3 id="by-department">By department</h3>
                <div class="table-wrap" tabindex="0" role="region" aria-labelledby="by-department">
                    <table class="table">
                        <caption class="visually-hidden">Review work by department, last {{ \App\Desk\Overview::DAYS }} days</caption>
                        <thead>
                            <tr><th scope="col">Department</th><th scope="col" class="num">People</th><th scope="col" class="num">Sessions</th><th scope="col" class="num">Minutes</th><th scope="col" class="num">Cards decided</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($act['departments'] as $row)
                                <tr><th scope="row">{{ $row['name'] }}</th><td class="num">{{ number_format($row['people']) }}</td><td class="num">{{ number_format($row['sessions']) }}</td><td class="num">{{ number_format($row['minutes']) }}</td><td class="num">{{ number_format($row['decided']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <h3 id="by-person">By person</h3>
                <div class="table-wrap" tabindex="0" role="region" aria-labelledby="by-person">
                    <table class="table">
                        <caption class="visually-hidden">Review work by person, last {{ \App\Desk\Overview::DAYS }} days, most cards first</caption>
                        <thead>
                            <tr><th scope="col">Person</th><th scope="col">Department</th><th scope="col" class="num">Sessions</th><th scope="col" class="num">Minutes</th><th scope="col" class="num">Cards decided</th></tr>
                        </thead>
                        <tbody>
                            @foreach ($act['people'] as $row)
                                <tr>
                                    <th scope="row">@if ($row['membership'])<a href="{{ route('people.show', $row['membership']) }}">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</th>
                                    <td>{{ $row['department'] }}</td><td class="num">{{ number_format($row['sessions']) }}</td><td class="num">{{ number_format($row['minutes']) }}</td><td class="num">{{ number_format($row['decided']) }}</td>
                                </tr>
                            @endforeach
                            @if ($act['others'])
                                <tr><th scope="row">{{ $plural($act['others']['people'], 'other person', 'other people') }}</th><td></td><td class="num">{{ number_format($act['others']['sessions']) }}</td><td class="num">{{ number_format($act['others']['minutes']) }}</td><td class="num">{{ number_format($act['others']['decided']) }}</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    <div class="dash-col">
        <section class="card stack order-2" aria-labelledby="waiting">
            <div class="card-head">
                <h2 id="waiting">Cards waiting per person</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('knowledge.queue') }}">Queue</a>
            </div>
            @if ($wait['people']->isEmpty())
                <p class="muted">{{ $wait['unheld'] > 0 ? 'Cards wait, but nobody who reviews cards has their topics.' : 'No card waits for anyone.' }}</p>
            @else
                <ul class="list">
                    @foreach ($wait['people'] as $row)
                        <li class="row">
                            <div class="row-main">
                                <a class="row-title" href="{{ route('knowledge.queue', ['person' => $row['user']]) }}">{{ $row['name'] }}</a>
                                <span class="row-meta">{{ $row['department'] ?? 'No department' }} · {{ number_format($row['given']) }} given to them, {{ number_format($row['topics']) }} in their topics</span>
                            </div>
                            <span class="row-num" aria-hidden="true">{{ number_format($row['given'] + $row['topics']) }}</span>
                        </li>
                    @endforeach
                </ul>
                @if ($wait['others'] > 0)
                    <p class="muted">And {{ $plural($wait['others'], 'other person', 'other people') }}.</p>
                @endif
                <p class="row-meta">Cards of a topic nobody holds wait for everyone with that topic, so they count for each of them.</p>
            @endif
        </section>

        <section class="card stack order-3" aria-labelledby="public">
            <div class="card-head">
                <h2 id="public">Public, last {{ \App\Desk\Overview::DAYS }} days</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('publish.preview') }}">Public preview</a>
            </div>
            @if ($pub['stats'] === null)
                <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>The public database cannot be reached right now, so the numbers of the public copy are missing.</span></p>
            @endif
            <ul class="legend" aria-label="Changes to the public copy">
                <li><b>{{ number_format($pub['added']) }}</b> added</li>
                <li><b>{{ number_format($pub['changed']) }}</b> changed</li>
                <li><b>{{ number_format($pub['removed']) }}</b> removed by batches</li>
                <li><b>{{ number_format($pub['withdrawn']) }}</b> withdrawn at once</li>
            </ul>
            @if ($pub['batches']->isEmpty())
                <p class="muted">No publish batch went out in the last {{ \App\Desk\Overview::DAYS }} days.</p>
            @else
                <ul class="list">
                    @foreach ($pub['batches'] as $batch)
                        <li class="row">
                            <div class="row-main">
                                <a class="row-title" href="{{ route('publish.batch', $batch->id) }}">Batch {{ $batch->number }}</a>
                                <span class="row-meta">{{ number_format($batch->added) }} added · {{ number_format($batch->changed) }} changed · {{ number_format($batch->removed) }} removed · signed by {{ $batch->signer?->name ?? 'someone' }}, <time datetime="{{ $batch->published_at->toIso8601String() }}">{{ $batch->published_at->format('j M') }}</time></span>
                            </div>
                            @include('publish._chip', ['batch' => $batch])
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($pub['rolledBack'] > 0)
                <p class="muted">{{ $plural($pub['rolledBack'], 'batch was', 'batches were') }} rolled back.</p>
            @endif
        </section>

        <section class="card stack order-5" aria-labelledby="tasks">
            <div class="card-head">
                <h2 id="tasks">Tasks</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('tasks') }}">Tasks</a>
            </div>
            <ul class="list">
                <li class="row"><span>On the open board{{ $tasks['oldest'] ? ', oldest waiting '.$ago($tasks['oldest']) : '' }}</span><span class="row-num">{{ number_format($tasks['board']) }}</span></li>
                <li class="row"><span>With a department, not claimed</span><span class="row-num">{{ number_format($tasks['departments']) }}</span></li>
                <li class="row"><span>With a person</span><span class="row-num">{{ number_format($tasks['held']) }}</span></li>
                <li class="row"><span>Past their due date</span><span class="row-num">{{ number_format($tasks['overdue']) }}</span></li>
            </ul>
        </section>

        <section class="card stack order-6" aria-labelledby="points">
            <div class="card-head">
                <h2 id="points">Points this month</h2>
                <a class="btn btn-ghost btn-sm" href="{{ route('points') }}">Points</a>
            </div>
            @php($pts = $overview['points'])
            @if ($pts['totals']['total'] === 0 && $pts['totals']['badges'] === 0)
                <p class="muted">No points yet. They come with checked results: answers, corrections, settled conflicts, statements found true.</p>
            @else
                <p class="muted">{{ $plural($pts['totals']['month'], 'point', 'points') }} this month, {{ $plural($pts['totals']['badges'], 'badge', 'badges') }} earned in all. By department, the comparison everyone sees.</p>
                <ul class="list">
                    @foreach ($pts['departments'] as $row)
                        <li class="row"><span class="row-main"><span>{{ $row['name'] }}</span><span class="row-meta">{{ $plural($row['people'], 'person', 'people') }} · {{ number_format($row['total']) }} in all · {{ $plural($row['badges'], 'badge', 'badges') }}</span></span><span class="row-num">{{ number_format($row['month']) }}</span></li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>
</div>
@endsection
