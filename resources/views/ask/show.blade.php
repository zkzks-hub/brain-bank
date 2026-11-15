{{--
    One conversation in Ask (B11), phone first: each question and its answer, oldest first (the latest
    Ask::TURNS_SHOWN). While a question is answered the page checks again by itself for a few minutes.
    Then a follow-up question, and Delete. Only the person who has the conversation opens it.
--}}
@extends('shell')

@section('title', $chat->title)

@if ($checking)
    @section('head')
        <meta http-equiv="refresh" content="{{ $checkSeconds }}">
    @endsection
@endif

@section('content')
<a class="back-link" href="{{ route('ask') }}"><x-icon name="arrow-left" />Ask</a>
<div class="page-head">
    <div class="stack-sm">
        <h1 class="ask-title">{{ $chat->title }}</h1>
        <p class="muted">{{ trans_choice(':n question|:n questions', $chat->turns, ['n' => $chat->turns]) }} · only you see this conversation</p>
    </div>
</div>

@foreach (['general', 'board', 'family', 'product'] as $field)
    @if ($errors->has($field))
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first($field) }}</span></p>
    @endif
@endforeach

@if ($earlier)
    <p class="muted">Earlier questions of this conversation are not shown: it shows the latest {{ \App\Knowledge\Ask::TURNS_SHOWN }}.</p>
@endif

<ol class="ask-thread" role="list" aria-label="Questions and answers">
    @foreach ($messages as $m)
        @include('ask._turn', ['m' => $m, 'last' => $loop->last])
    @endforeach
</ol>

@if ($busy)
    <p class="muted" role="status">{{ $checking ? 'This page checks again every '.$checkSeconds.' seconds.' : 'Check again in a moment.' }}
        <a href="{{ route('ask.show', $chat) }}">Check now</a>@if ($checking) · <a href="{{ route('ask.show', [$chat, 'wait' => 'off']) }}">Stop checking by itself</a>@endif
    </p>
@endif

@include('ask._form', ['chat' => $chat, 'chosen' => null, 'label' => 'Ask a follow-up question'])

<details class="disclosure">
    <summary>Delete this conversation</summary>
    <form class="stack-sm" method="post" action="{{ route('ask.delete', $chat) }}">
        @csrf
        <p class="hint measure">The questions and answers are deleted for good. Questions you sent to the open board stay there, since colleagues work on them.</p>
        <div><button type="submit" class="btn btn-danger btn-sm"><x-icon name="x" />Delete for good</button></div>
    </form>
</details>
@endsection
