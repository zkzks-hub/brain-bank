{{--
    Questions the website advisor could not answer, or answered in part, from the public copy (plan A14; docs/ADVISOR.md).
    Each is what a visitor wanted and the public copy does not say: the next knowledge to check and publish.
--}}
@extends('shell')

@section('title', 'Not answered · Website advisor')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Not answered</h1>
        <p class="muted measure">What visitors asked that the public copy of {{ $company->name }} does not answer, newest first. A question here means the knowledge is missing, not yet checked, or still internal. Test it in Review (Test) to see what your own knowledge says.</p>
    </div>
</div>

@include('advisor._subnav', ['here' => 'questions'])

@if ($messages === null)
    @include('advisor._unreachable')
@elseif ($messages->isEmpty())
    <div class="card empty"><p class="muted">No unanswered question. Questions the advisor could not answer from the public copy appear here.</p></div>
@else
    <ul class="list card" aria-label="Questions not answered, newest first">
        @foreach ($messages as $m)
            <li class="row advisor-row">
                <div class="row-main">
                    <span class="row-title">{{ $m->question }}</span>
                    <span class="row-meta">
                        <time datetime="{{ $m->created_at->toIso8601String() }}">{{ $m->created_at->format('j M Y, H:i') }}</time> UTC
                        @if ($m->missing) · Missing: {{ $m->missing }} @endif
                        · <a href="{{ route('advisor.show', $m->conversation_id) }}#turn-{{ $m->turn }}">Conversation<span class="visually-hidden">: {{ \Illuminate\Support\Str::limit($m->question, 60) }}</span></a>
                    </span>
                </div>
                <span class="cluster">@include('advisor._status', ['message' => $m])</span>
            </li>
        @endforeach
    </ul>
    @include('pagination', ['paginator' => $messages])
@endif
@endsection
