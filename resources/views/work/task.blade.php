{{--
    One task (system plan 13; docs/WORK.md): what it is about, who has it and since when, and what the
    reader may do: claim it (people who may answer it), review or answer it, pass it on or give it back
    (the person who has it), give it to someone with a due date (Super Admin, CEO, C4). Its history comes
    from the activity log. Each form opens under the task (?step=), no scripts.
--}}
@extends('shell')

@section('title', 'Task')

@section('content')
@php
    $title = \App\Http\Controllers\Work\TaskController::title($task);
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $ago = fn ($date) => $date->diffForHumans(['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
    $here = fn (?string $step) => route('tasks.show', $step ? ['task' => $task, 'step' => $step] : $task);
    $gap = $task->gap;
    $card = $task->card;
    $escalateNext = $task->forwards + 1 >= \App\Work\Tasks::ESCALATE_AT;
    // A question a colleague sent from Ask (docs/ASK.md): its whole text and who asked it.
    $asked = $gap?->kind === 'asked' && $gap->asked_question_id
        ? \App\Models\AskedQuestion::query()->where('tenant_id', $task->tenant_id)->with('asker:id,name')->find($gap->asked_question_id) : null;
@endphp
<div class="page-head">
    <div class="stack-sm">
        <p class="muted"><a href="{{ $canManage ? route('tasks') : route('board') }}">{{ $canManage ? 'Tasks' : 'Open board' }}</a></p>
        <h1>{{ \App\Models\Task::KINDS[$task->kind] ?? 'Task' }}</h1>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif

<section class="card stack" aria-labelledby="about">
    <h2 id="about" class="visually-hidden">What it is about</h2>
    @if ($card?->kind === 'draft' && $card->question)
        <p class="muted">{{ \App\Knowledge\Questions::text((string) $card->question) }}</p>
    @endif
    <p class="task-title">{{ $asked ? $asked->question : $title }}</p>
    @if ($asked)
        <p class="muted">Asked in Ask by {{ $asked->asker?->name ?? 'a former colleague' }}, <time datetime="{{ $asked->created_at->toIso8601String() }}">{{ $asked->created_at->format('j M Y') }}</time>. The knowledge had no answer to it.</p>
    @endif
    @if ($task->kind === 'question' && $gap?->kind === 'question' && $gap->detail)
        <p><strong>Missing:</strong> {{ $gap->detail }}</p>
    @endif
    <dl class="details">
        <div><dt>Family</dt><dd>{{ $task->family?->name ?? 'No family' }}</dd></div>
        @if ($task->topic)
            <div><dt>Topic</dt><dd>{{ $task->topic }}: {{ $topics[$task->topic] ?? '' }}</dd></div>
        @endif
        <div><dt>State</dt><dd>
            {{ \App\Models\Task::STATES[$task->state] ?? $task->state }}
            @if (! $task->isActive() && $task->end_reason)
                <span class="muted">· {{ \App\Models\Task::END_REASONS[$task->end_reason] ?? $task->end_reason }}{{ $task->finisher ? ', by '.$task->finisher->name : '' }}</span>
            @endif
        </dd></div>
        @if ($task->isActive())
            <div><dt>{{ $task->state === 'held' ? 'With' : 'Waiting on' }}</dt><dd>
                {{ $task->ownerLabel() }}
                <span class="muted">· {{ $task->held_via ? strtolower(\App\Models\Task::HELD_VIA[$task->held_via]).', ' : '' }}<time datetime="{{ $task->owned_at->toIso8601String() }}">{{ $ago($task->owned_at) }}</time> ago</span>
            </dd></div>
            <div><dt>Takes</dt><dd>about {{ \App\Work\Tasks::MINUTES[$task->kind] ?? 1 }} min</dd></div>
        @endif
        @if ($task->due_on)
            <div><dt>Due</dt><dd><time datetime="{{ $task->due_on->toDateString() }}">{{ $task->due_on->format('j M Y') }}</time>{{ $task->isOverdue() ? ' (past due)' : '' }}</dd></div>
        @endif
        @if ($task->note && $task->isActive())
            <div><dt>Note</dt><dd><q>{{ $task->note }}</q></dd></div>
        @endif
    </dl>
    <div class="cluster">
        @if ($task->isOverdue())
            <span class="chip chip-danger">Past due</span>
        @elseif ($task->flagged_at && $task->isActive())
            <span class="chip chip-warning">Waiting long</span>
        @endif
        @if ($task->escalated_at && $task->isActive())
            <span class="chip chip-warning">Forwarded twice</span>
        @endif
    </div>

    @include('work._discussion-link')

    @if ($task->isActive())
        <div class="cluster">
            @if ($canClaim)
                <form method="post" action="{{ route('tasks.claim', $task) }}">
                    @csrf
                    <button type="submit" class="btn"><x-icon name="check" />Claim it</button>
                </form>
            @endif
            @if ($holds && $task->kind === 'card')
                <form method="post" action="{{ route('review.start') }}">
                    @csrf
                    <input type="hidden" name="card" value="{{ $task->card_id }}">
                    <button type="submit" class="btn"><x-icon name="cards" />Review it now<x-icon name="arrow-right" /></button>
                </form>
            @elseif ($holds && $task->kind === 'question' && $task->catalog_family_id)
                <a class="btn" href="{{ route('review.add', array_filter(['family' => $task->catalog_family_id, 'question' => $gap?->kind === 'question' ? $gap->question : null, 'asked' => $asked?->id, 'product' => $gap?->site_id])) }}"><x-icon name="pencil" />Answer it in your words<x-icon name="arrow-right" /></a>
            @endif
            @if ($holds)
                <a class="btn btn-secondary" href="{{ $here('forward').'#step' }}"><x-icon name="forward" />Pass it on</a>
                <form method="post" action="{{ route('tasks.give-back', $task) }}">
                    @csrf
                    <button type="submit" class="btn btn-ghost"><x-icon name="undo" />Give back to the board</button>
                </form>
            @endif
            @if ($canManage)
                <a class="btn btn-secondary" href="{{ $here('assign').'#step' }}"><x-icon name="users" />Give it to someone</a>
            @endif
        </div>
        @if ($holds && $task->kind === 'question')
            <p class="muted measure">A colleague checks what you add. When they find it true, the question closes and this task is done, with your name.</p>
        @endif
    @endif
</section>

@if ($step === 'forward' && $forwardTargets)
    <form class="card stack" id="step" method="post" action="{{ route('tasks.forward', $task) }}" novalidate>
        @csrf
        <h2>Pass it on</h2>
        @if ($escalateNext)
            <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>This was forwarded once already without an answer. Forwarding it to a person or a department now sends it to the open board instead, and the CEO sees it.</span></p>
        @endif
        @include('work._targets', ['targets' => $forwardTargets, 'topic' => $task->topic, 'legend' => 'Who should have it'])
        <x-field name="note" type="textarea" label="A note for them" :maxlength="\App\Work\Tasks::NOTE_MAX" />
        <div class="cluster">
            <button type="submit" class="btn"><x-icon name="forward" />Pass it on</button>
            <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
        </div>
    </form>
@elseif ($step === 'assign' && $assignTargets)
    <form class="card stack" id="step" method="post" action="{{ route('tasks.assign', $task) }}" novalidate>
        @csrf
        <h2>Give it to someone</h2>
        <p class="muted measure">Giving is not a forward: it does not count toward the two forwards that send a task to the open board.</p>
        @include('work._targets', ['targets' => $assignTargets, 'topic' => $task->topic, 'legend' => 'Who should have it', 'queue' => $task->kind === 'card',
            'selected' => match ($task->owner_type) { 'person' => 'p:'.$task->owner_user_id, 'department' => 'd:'.$task->owner_department_id, default => 'board' }])
        <x-field name="due" type="date" label="Due date" :value="$task->due_on?->toDateString()" hint="Past this date the task shows as past due on the task desk." />
        <x-field name="note" type="textarea" label="A note for them" :maxlength="\App\Work\Tasks::NOTE_MAX" />
        <div class="cluster">
            <button type="submit" class="btn"><x-icon name="check" />Save</button>
            <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
        </div>
    </form>
@endif

<section class="stack" aria-labelledby="history">
    <h2 id="history">History</h2>
    @if ($history->isEmpty())
        <div class="card empty"><p class="muted">Nothing happened to this task yet.</p></div>
    @else
        <ul class="list card" aria-label="What happened to this task">
            @foreach ($history as $entry)
                <li><x-activity-entry :entry="$entry" /></li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
