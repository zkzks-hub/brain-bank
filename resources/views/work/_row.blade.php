{{--
    One task in a list (the open board, the task desk): what it is about, where it is, its age and the
    time it takes. $claim: show the Claim button. $owner: say who has it. A fixed number of queries
    (the controller loads the card, its fact, the gap, the family and the owner).
--}}
@php
    $claim ??= false;
    $owner ??= true;
    $title = \App\Http\Controllers\Work\TaskController::title($task);
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $age = $task->owned_at->diffForHumans(['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
    $minutes = \App\Work\Tasks::MINUTES[$task->kind] ?? 1;
@endphp
<li class="card stack-sm">
    <div class="card-head">
        <div class="stack-sm">
            <a class="row-title" href="{{ route('tasks.show', $task) }}">{{ \Illuminate\Support\Str::limit($title, 180) }}</a>
            <span class="row-meta">
                {{ \App\Models\Task::KINDS[$task->kind] ?? $task->kind }}
                @if ($task->card?->kind === 'draft' && $task->card->question)
                    · {{ \App\Knowledge\Questions::text((string) $task->card->question) }}
                @endif
                · {{ $task->family?->name ?? 'No family' }}
                @if ($task->topic)
                    · <span title="{{ $topics[$task->topic] ?? '' }}">{{ $task->topic }}<span class="visually-hidden">: {{ $topics[$task->topic] ?? '' }}</span></span>
                @endif
            </span>
            <span class="row-meta">
                @if ($owner)
                    <strong>{{ $task->isActive() ? ($task->state === 'held' ? 'With' : 'Waiting on') : 'Was with' }}</strong> {{ $task->ownerLabel() }} ·
                @endif
                @if ($task->isActive())
                    <time datetime="{{ $task->owned_at->toIso8601String() }}">{{ $age }}</time> {{ $task->state === 'held' ? 'with them' : 'waiting' }}
                    · about {{ $minutes }} min
                @elseif ($task->ended_at)
                    {{ \App\Models\Task::STATES[$task->state] }} <time datetime="{{ $task->ended_at->toIso8601String() }}">{{ $task->ended_at->format('j M Y') }}</time>{{ $task->finisher ? ' by '.$task->finisher->name : '' }}
                @endif
                @if ($task->due_on)
                    · due <time datetime="{{ $task->due_on->toDateString() }}">{{ $task->due_on->format('j M Y') }}</time>
                @endif
            </span>
            @if ($task->note && $task->isActive())
                <span class="row-meta"><strong>Note:</strong> <q>{{ $task->note }}</q></span>
            @endif
        </div>
        <span class="cluster">
            @if ($task->isOverdue())
                <span class="chip chip-danger">Past due</span>
            @elseif ($task->flagged_at && $task->isActive())
                <span class="chip chip-warning">Waiting long</span>
            @endif
            @if ($task->escalated_at && $task->isActive())
                <span class="chip chip-warning">Forwarded twice</span>
            @endif
            @if ($task->owner_type === 'department' && $task->isActive())
                <span class="chip chip-info">{{ $task->department?->name ?? 'Department' }}</span>
            @endif
        </span>
    </div>
    @if ($claim)
        <form method="post" action="{{ route('tasks.claim', $task) }}">
            @csrf
            <button type="submit" class="btn btn-secondary btn-sm"><x-icon name="check" />Claim<span class="visually-hidden">: {{ \Illuminate\Support\Str::limit($title, 80) }}</span></button>
        </form>
    @endif
</li>
