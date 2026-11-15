{{--
    The open board (B8, system plan 13.3; docs/WORK.md), phone first: what I have, then the open tasks
    I may claim (on the open board, or with my department), oldest first, with filters for family,
    topic, where and age. Each line has a time estimate and one button: Claim. Points come later (S10).
--}}
@extends('shell')

@section('title', 'Open board')

@section('content')
@php
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $filters = array_filter($filter);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Open board</h1>
        <p class="muted measure">Work nobody has yet: cards someone could not answer and sent on, and questions the knowledge of {{ $company->name }} cannot answer. Claim one you know about; it is yours for {{ \App\Work\Tasks::CLAIM_DAYS }} days, then it comes back here.</p>
    </div>
    @if ($canManage)
        <div class="page-head-actions"><a class="btn btn-ghost" href="{{ route('tasks') }}"><x-icon name="tasks" />All tasks</a></div>
    @endif
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

<section class="stack" aria-labelledby="mine">
    <h2 id="mine">Yours: {{ number_format($mine->count()) }}</h2>
    @if ($mine->isEmpty())
        <div class="card empty"><p class="muted">Nothing is with you. What you claim, and what someone forwards or gives to you, shows here.</p></div>
    @else
        <ul class="fact-list" aria-label="Your tasks">
            @foreach ($mine as $task)
                @include('work._row', ['task' => $task, 'owner' => false])
            @endforeach
        </ul>
    @endif
</section>

<section class="stack" aria-labelledby="open">
    <h2 id="open">To claim</h2>
    <form class="card filters" method="get" action="{{ route('board') }}" aria-label="Filter the open board">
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
            <label class="label" for="f-topic">Topic</label>
            <select class="input" id="f-topic" name="topic">
                <option value="">Every topic</option>
                @foreach ($topics as $key => $label)
                    <option value="{{ $key }}" @selected($filter['topic'] === $key)>{{ $key }}: {{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-where">Where</label>
            <select class="input" id="f-where" name="where">
                <option value="">The board and {{ $membership->department?->name ?? 'my department' }}</option>
                <option value="board" @selected($filter['where'] === 'board')>The open board</option>
                @if ($membership->department_id)
                    <option value="department" @selected($filter['where'] === 'department')>{{ $membership->department->name }} only</option>
                @endif
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-age">Age</label>
            <select class="input" id="f-age" name="age">
                <option value="">Any age</option>
                @foreach (\App\Http\Controllers\Work\TaskController::AGES as $key => $label)
                    <option value="{{ $key }}" @selected($filter['age'] === (string) $key)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filters)
                <a class="btn btn-ghost" href="{{ route('board') }}">Clear</a>
            @endif
        </div>
    </form>

    @if ($tasks->isEmpty())
        <div class="card empty"><p class="muted">
            {{ $filters ? 'Nothing to claim in this view.' : 'Nothing to claim. When someone cannot answer a card, or a question stays open, it shows here for the people who hold its topic.' }}
        </p></div>
    @else
        <ul class="fact-list" aria-label="Tasks to claim">
            @foreach ($tasks as $task)
                @include('work._row', ['task' => $task, 'claim' => true])
            @endforeach
        </ul>
        @include('pagination', ['paginator' => $tasks])
    @endif
</section>
@endsection
