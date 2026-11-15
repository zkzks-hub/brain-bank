{{--
    The task desk (A21, and Tasks on the CEO desk, system plan 6.2 and 13; docs/WORK.md): every task of
    the company, its owner and its age; who has how many, what each department holds, what waited too
    long or was forwarded twice, and the age of the open board. Assigning is on each task's page.
--}}
@extends('shell')

@section('title', 'Tasks')

@section('content')
@php
    $tabs = ['active' => 'Open and held', 'done' => 'Done', 'cancelled' => 'No longer needed'];
    $filters = array_filter(['owner' => $filter['owner'], 'kind' => $filter['kind'], 'family' => $filter['family'], 'flag' => $filter['flag']]);
    $ago = fn ($date) => $date->diffForHumans(['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Tasks</h1>
        <p class="muted measure">Work that someone of {{ $company->name }} forwarded, sent to the open board or was given, and the questions the knowledge cannot answer yet. Open a task to give it to a person or a department, with a due date.</p>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

<div class="stat-grid" role="group" aria-label="Tasks now">
    <a class="card stat" href="{{ route('tasks', ['owner' => 'board']) }}">
        <span class="stat-note">On the open board</span>
        <span class="stat-value">{{ number_format($counts['board']) }}</span>
        <span class="stat-note">{{ $counts['oldest'] ? 'oldest waiting '.$ago($counts['oldest']) : 'nothing waiting' }}</span>
    </a>
    <a class="card stat" href="{{ route('tasks', ['owner' => 'department']) }}">
        <span class="stat-note">With a department</span>
        <span class="stat-value">{{ number_format($counts['departments']) }}</span>
        <span class="stat-note">waiting for one of its people to claim</span>
    </a>
    <a class="card stat" href="{{ route('tasks', ['owner' => 'person']) }}">
        <span class="stat-note">With a person</span>
        <span class="stat-value">{{ number_format($counts['held']) }}</span>
        <span class="stat-note">claimed, forwarded or given</span>
    </a>
    <a class="card stat" href="{{ route('tasks', ['flag' => 'flagged']) }}">
        <span class="stat-note">Waiting too long</span>
        <span class="stat-value">{{ number_format($counts['flagged']) }}</span>
        <span class="stat-note">{{ \App\Work\Tasks::FLAG_DAYS }} days with one owner, or past due ({{ number_format($counts['overdue']) }})</span>
    </a>
    <a class="card stat" href="{{ route('tasks', ['flag' => 'escalated']) }}">
        <span class="stat-note">Forwarded twice</span>
        <span class="stat-value">{{ number_format($counts['escalated']) }}</span>
        <span class="stat-note">went to the open board without an answer</span>
    </a>
</div>

@if ($byPerson->isNotEmpty() || $byDepartment->isNotEmpty())
    <section class="stack" aria-labelledby="who">
        <h2 id="who">Who has what</h2>
        @if ($byPerson->isNotEmpty())
            <div class="table-wrap" tabindex="0" role="region" aria-labelledby="who-people">
                <table class="table">
                    <caption id="who-people" class="caption">By person</caption>
                    <thead>
                        <tr><th scope="col">Person</th><th scope="col">Department</th><th scope="col" class="num">Has</th><th scope="col" class="num">Past due</th><th scope="col" class="num">Waiting too long</th><th scope="col">Oldest</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($byPerson as $row)
                            <tr><th scope="row">{{ $row['name'] }}</th><td>{{ $row['department'] ?? 'No department' }}</td><td class="num">{{ number_format($row['n']) }}</td><td class="num">{{ number_format($row['overdue']) }}</td><td class="num">{{ number_format($row['flagged']) }}</td><td>{{ $row['oldest'] ? $ago($row['oldest']) : '' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        <div class="table-wrap" tabindex="0" role="region" aria-labelledby="who-departments">
            <table class="table">
                <caption id="who-departments" class="caption">By department</caption>
                <thead>
                    <tr><th scope="col">Department</th><th scope="col" class="num">Not claimed</th><th scope="col" class="num">Its people have</th><th scope="col" class="num">Past due</th><th scope="col" class="num">Waiting too long</th><th scope="col">Oldest</th></tr>
                </thead>
                <tbody>
                    @foreach ($byDepartment as $row)
                        <tr><th scope="row">{{ $row['name'] }}</th><td class="num">{{ number_format($row['unclaimed']) }}</td><td class="num">{{ number_format($row['held']) }}</td><td class="num">{{ number_format($row['overdue']) }}</td><td class="num">{{ number_format($row['flagged']) }}</td><td>{{ $row['oldest'] ? $ago($row['oldest']) : '' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

<section class="stack" aria-labelledby="list">
    <h2 id="list">{{ $tabs[$filter['show']] }}</h2>
    <form class="card filters" method="get" action="{{ route('tasks') }}" aria-label="Filter the tasks">
        @if ($filter['show'] !== 'active')
            <input type="hidden" name="show" value="{{ $filter['show'] }}">
        @endif
        <div class="field">
            <label class="label" for="f-owner">With</label>
            <select class="input" id="f-owner" name="owner">
                <option value="">Anyone</option>
                @foreach (\App\Models\Task::OWNERS as $key => $label)
                    <option value="{{ $key }}" @selected($filter['owner'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-kind">Kind</label>
            <select class="input" id="f-kind" name="kind">
                <option value="">Every kind</option>
                @foreach (\App\Models\Task::KINDS as $key => $label)
                    <option value="{{ $key }}" @selected($filter['kind'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-family">Family</label>
            <select class="input" id="f-family" name="family">
                <option value="">Every family</option>
                @foreach ($families as $family)
                    <option value="{{ $family->id }}" @selected($filter['family'] === $family->id)>{{ $family->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-flag">Needs a look</label>
            <select class="input" id="f-flag" name="flag">
                <option value="">Everything</option>
                @foreach (\App\Http\Controllers\Work\TaskController::DESK_FLAGS as $key => $label)
                    <option value="{{ $key }}" @selected($filter['flag'] === $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filters)
                <a class="btn btn-ghost" href="{{ route('tasks', array_filter(['show' => $filter['show'] === 'active' ? null : $filter['show']])) }}">Clear</a>
            @endif
        </div>
    </form>

    <nav class="subnav subnav-wrap" aria-label="Show">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('tasks', array_filter($filters + ['show' => $key === 'active' ? null : $key])) }}" @if ($filter['show'] === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    @if ($tasks->isEmpty())
        <div class="card empty"><p class="muted">{{ $filters ? 'No task in this view.' : 'No tasks yet. A task starts when someone forwards a card or sends it to the open board, and when a question stays open.' }}</p></div>
    @else
        <ul class="fact-list" aria-label="Tasks">
            @foreach ($tasks as $task)
                @include('work._row', ['task' => $task])
            @endforeach
        </ul>
        @include('pagination', ['paginator' => $tasks])
    @endif
</section>
@endsection
