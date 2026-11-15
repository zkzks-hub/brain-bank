{{--
    The weekly summary (system plan 7, "Views"; docs/WORK.md "Part 2"): one week, in the reader's time zone.
    A company (its CEOs, the Super Admin inside it): sign-ins, review sessions, cards decided by person,
    lockouts, fast approvals, and the tasks that need a manager now. The platform (the Super Admin): the same
    numbers per company. Read from the log and the decisions; nothing is stored.
--}}
@extends('shell')

@section('title', 'Weekly summary')

@section('content')
@php
    $fast = \App\Knowledge\Review::FAST_SECONDS;
    $label = $weeks[$week] ?? $week;
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <p class="eyebrow">{{ $platform ? 'Platform' : $company->name }}</p>
        <h1>Weekly summary</h1>
        <p class="muted measure">{{ $label }}, in your time zone ({{ \App\Knowledge\WeeklyEmails::zoneLabel($zone) }}). {{ $platform ? 'It also comes on your bell on your weekly day.' : 'Each CEO also gets it on the bell on their weekly day.' }} The details are in the activity log.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="{{ $platform ? route('platform.activity') : route('activity') }}"><x-icon name="activity" />Activity log</a>
    </div>
</div>

<form class="card filters" method="get" action="{{ $platform ? route('platform.activity.summary') : route('activity.summary') }}" aria-label="Choose the week">
    <div class="field">
        <label class="label" for="f-week">Week</label>
        <select class="input" id="f-week" name="week">
            @foreach ($weeks as $key => $text)
                <option value="{{ $key }}" @selected($key === $week)>{{ $text }}</option>
            @endforeach
        </select>
    </div>
    <div class="form-actions"><button type="submit" class="btn btn-secondary">Show</button></div>
</form>

@if (! $platform)
    <div class="stat-grid" role="group" aria-label="The week in numbers">
        <div class="card stat">
            <span class="stat-note">Sign-ins</span>
            <span class="stat-value">{{ number_format($numbers['signIns']) }}</span>
            <span class="stat-note">by {{ $plural($numbers['signInPeople'], 'person', 'people') }}</span>
        </div>
        <div class="card stat">
            <span class="stat-note">Review sessions</span>
            <span class="stat-value">{{ number_format($numbers['sessions']) }}</span>
            <span class="stat-note">{{ $plural($numbers['sessionPeople'], 'person', 'people') }}, {{ $plural($numbers['minutes'], 'minute', 'minutes') }} on cards</span>
        </div>
        <div class="card stat">
            <span class="stat-note">Cards decided</span>
            <span class="stat-value">{{ number_format($numbers['decided']) }}</span>
            <span class="stat-note">{{ $plural($numbers['skipped'], 'skip', 'skips') }} apart</span>
        </div>
        <div class="card stat">
            <span class="stat-note">Lockouts</span>
            <span class="stat-value">{{ number_format($numbers['lockouts']) }}</span>
            <span class="stat-note">{{ $numbers['lockouts'] === 0 ? 'none this week' : $plural($numbers['lockedAccounts'], 'account', 'accounts') }}</span>
        </div>
        <div class="card stat">
            <span class="stat-note">Fast approvals</span>
            <span class="stat-value">{{ number_format($numbers['fast']) }}</span>
            <span class="stat-note">under {{ $fast }} seconds{{ $numbers['fast'] > 0 ? ', by '.$plural($numbers['fastPeople'], 'person', 'people') : '' }}</span>
        </div>
    </div>
    <p class="hint measure">A fast approval took under {{ $fast }} seconds from the card showing. A few are normal for obvious cards; many from one person may mean cards are approved without reading.</p>

    <section class="stack" aria-labelledby="by-person">
        <h2 id="by-person">Cards by person</h2>
        @if ($numbers['people']->isEmpty())
            <div class="card empty"><p class="muted">No card was decided this week.</p></div>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-label="Table of cards by person">
                <table class="table summary-table">
                    <caption class="visually-hidden">Cards decided by each person, {{ $label }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">Person</th>
                            <th scope="col" class="num">Decided</th>
                            <th scope="col" class="num">Approved</th>
                            <th scope="col" class="num">Corrected</th>
                            <th scope="col" class="num">Not true</th>
                            <th scope="col" class="num">Staff only</th>
                            <th scope="col" class="num">Forwarded</th>
                            <th scope="col" class="num">Fast</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($numbers['people'] as $row)
                            <tr>
                                <th scope="row">{{ $row['name'] }}</th>
                                <td class="num">{{ number_format($row['decided']) }}</td>
                                <td class="num">{{ number_format($row['approve']) }}</td>
                                <td class="num">{{ number_format($row['correct']) }}</td>
                                <td class="num">{{ number_format($row['reject']) }}</td>
                                <td class="num">{{ number_format($row['internal']) }}</td>
                                <td class="num">{{ number_format($row['forward']) }}</td>
                                <td class="num">@if ($row['fast'] > 0)<span class="chip chip-warning">{{ number_format($row['fast']) }}</span>@else 0 @endif</td>
                            </tr>
                        @endforeach
                        @if ($numbers['others'])
                            <tr>
                                <th scope="row">{{ $plural($numbers['others']['people'], 'other person', 'other people') }}</th>
                                <td class="num">{{ number_format($numbers['others']['decided']) }}</td>
                                <td colspan="5"></td>
                                <td class="num">{{ number_format($numbers['others']['fast']) }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    <section class="stack" aria-labelledby="tasks-now">
        <h2 id="tasks-now">Tasks now</h2>
        <p class="muted">Not of the week: as they are at this moment.</p>
        <div class="stat-grid" role="group" aria-label="Tasks now">
            <a class="card stat" href="{{ route('tasks', ['owner' => 'board']) }}">
                <span class="stat-note">On the open board</span>
                <span class="stat-value">{{ number_format($tasks['board']) }}</span>
            </a>
            <a class="card stat" href="{{ route('tasks', ['flag' => 'escalated']) }}">
                <span class="stat-note">Forwarded twice</span>
                <span class="stat-value">{{ number_format($tasks['escalated']) }}</span>
            </a>
            <a class="card stat" href="{{ route('tasks', ['flag' => 'overdue']) }}">
                <span class="stat-note">Past due</span>
                <span class="stat-value">{{ number_format($tasks['overdue']) }}</span>
            </a>
        </div>
    </section>
@else
    <section class="stack" aria-labelledby="companies">
        <h2 id="companies">Companies</h2>
        @if ($all['companies']->isEmpty())
            <div class="card empty"><p class="muted">No company yet.</p></div>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-label="Table of companies">
                <table class="table summary-table">
                    <caption class="visually-hidden">The week of each company, {{ $label }}</caption>
                    <thead>
                        <tr>
                            <th scope="col">Company</th>
                            <th scope="col" class="num">Sign-ins</th>
                            <th scope="col" class="num">Sessions</th>
                            <th scope="col" class="num">Cards decided</th>
                            <th scope="col" class="num">Lockouts</th>
                            <th scope="col" class="num">Fast approvals</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($all['companies'] as $row)
                            @php($n = $row['numbers'])
                            <tr>
                                <th scope="row"><a href="{{ route('platform.companies.show', $row['company']) }}">{{ $row['company']->name }}</a></th>
                                <td class="num">{{ number_format($n['signIns']) }}</td>
                                <td class="num">{{ number_format($n['sessions']) }}</td>
                                <td class="num">{{ number_format($n['decided']) }}</td>
                                <td class="num">{{ number_format($n['lockouts']) }}</td>
                                <td class="num">@if ($n['fast'] > 0)<span class="chip chip-warning">{{ number_format($n['fast']) }}</span>@else 0 @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <p class="muted">Lockouts of accounts that are in no company (the platform team, or guessed addresses): <strong>{{ number_format($all['platformLockouts']) }}</strong>. Fast approvals took under {{ $fast }} seconds. For one company's people, open the company and its weekly summary.</p>
    </section>
@endif
@endsection
