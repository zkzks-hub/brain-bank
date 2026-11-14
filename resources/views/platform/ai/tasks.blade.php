{{-- Platform: task routing. For each AI task, where its requests go and how its last call ended. Super Admin only. --}}
@extends('shell')

@section('title', 'Task routing')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Task routing</h1>
        <p class="muted measure">Every AI request is one of these tasks. Each goes to its main model first and to its fallback when the main one fails. Tasks marked internal only go to providers that may receive internal knowledge.</p>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'tasks'])

<div class="table-wrap">
    <table class="table">
        <caption class="visually-hidden">AI tasks</caption>
        <thead>
            <tr>
                <th scope="col">Task</th>
                <th scope="col">Knowledge</th>
                <th scope="col">Main model</th>
                <th scope="col">Fallback</th>
                <th scope="col">Effort</th>
                <th scope="col">Last call</th>
            </tr>
        </thead>
        <tbody>
            @foreach (\App\Ai\Tasks::ALL as $name => $task)
                @php($route = $routes[$name] ?? null)
                <tr>
                    <td>
                        <span class="row-main">
                            <a href="{{ route('platform.ai.tasks.show', $name) }}">{{ $task['label'] }}</a>
                            <span class="row-meta">{{ $task['about'] }}</span>
                        </span>
                    </td>
                    <td>
                        @if ($task['data'] === 'internal')
                            <span class="chip chip-brass"><x-icon name="shield" />Internal</span>
                        @else
                            <span class="chip">Public</span>
                        @endif
                    </td>
                    <td>@include('platform.ai._route-model', ['model' => $route?->mainModel])</td>
                    <td>@include('platform.ai._route-model', ['model' => $route?->fallbackModel])</td>
                    <td>{{ \App\Ai\Providers::EFFORT[$route?->effort ?? $task['effort']] ?? '' }}</td>
                    <td>
                        @if ($call = $last[$name] ?? null)
                            <span class="stack-xs">
                                @include('platform.ai._outcome', ['outcome' => $call->outcome])
                                <span class="row-meta">{{ $call->created_at->diffForHumans() }}</span>
                            </span>
                        @else
                            <span class="muted">Never</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
@endsection
