{{--
    A message into the knowledge (system plan 14.3; docs/MESSAGES.md "Part 2"): its author, who adds
    knowledge (R2), chooses the family it is about. The Add form opens next with the message as its
    text, and from there it is an Add text like any other: split into statements, checked by the
    author, reviewed by a colleague. $families: the company's families that have products.
--}}
@extends('shell')

@section('title', 'Add your message to the knowledge')

@section('content')
<a class="back-link" href="{{ $back }}"><x-icon name="arrow-left" />{{ $conversation->isRoom() ? 'The room' : 'The conversation' }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Add your message to the knowledge</h1>
        <p class="muted measure">Choose the family your message is about. On the next screen you can change the text. Brain Bank splits it into short statements and shows them to you first; only the ones you keep go to a colleague for review.</p>
    </div>
</div>

<section class="card stack" aria-labelledby="your-message">
    <h2 id="your-message">Your message</h2>
    <p class="comment-body">{{ $message->body }}</p>
    <p class="row-meta">Written <time datetime="{{ $message->created_at->toIso8601String() }}" title="{{ \App\Chat\Messages::whenFull($message->created_at, auth()->user()) }}">{{ \App\Chat\Messages::when($message->created_at, auth()->user()) }}</time> in {{ $conversation->isRoom() ? 'the room' : 'a private conversation' }}</p>
</section>

@if ($families->isEmpty())
    <p class="alert alert-info"><x-icon name="info" /><span>No family of {{ $company->name }} has products yet, so nothing can be added now. Knowledge is added to a family once the site has sent its products.</span></p>
@else
    <form class="card stack" method="get" action="{{ route('messages.add', [$conversation->id, $message->id]) }}">
        <div class="field">
            <label class="label" for="f-family">Which family is it about</label>
            <select class="input" id="f-family" name="family" required @if ($error) aria-invalid="true" aria-describedby="f-family-error" @endif>
                <option value="">Choose a family</option>
                @foreach ($families as $family)
                    <option value="{{ $family->id }}">{{ $family->name }}</option>
                @endforeach
            </select>
            @if ($error)
                <p class="field-error" id="f-family-error"><x-icon name="alert-circle" />{{ $error }}</p>
            @endif
        </div>
        <div class="cluster">
            <button type="submit" class="btn">Go on<x-icon name="arrow-right" /></button>
            <a class="btn btn-ghost" href="{{ $back }}">Cancel</a>
        </div>
    </form>
@endif
@endsection
