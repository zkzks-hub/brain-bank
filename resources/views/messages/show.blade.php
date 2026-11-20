{{--
    One conversation in Messages (B12, system plan 14.3; docs/MESSAGES.md): the room, or a private
    conversation of two people. The newest page of messages, oldest first (earlier ones behind a link),
    and the form. Without scripts the page works as it is: "Check for new messages" loads it again.
    With them (public/js/messages.js, this page only), it asks for new messages every
    Messages::POLL_SECONDS seconds while it is on screen, and says so in the status line.
--}}
@extends('shell')

@section('title', $conversation->isRoom() ? 'The room' : 'Messages with '.$name)

@section('head')
    <script src="{{ asset('js/messages.js') }}?v={{ filemtime(public_path('js/messages.js')) }}" defer></script>
@endsection

@section('content')
@php
    $user = auth()->user();
    $here = $conversation->isRoom() ? route('messages.room') : route('messages.show', $conversation->id);
@endphp
<a class="back-link" href="{{ route('messages') }}"><x-icon name="arrow-left" />Messages</a>
<div class="page-head">
    <div class="stack-sm">
        <p class="muted">{{ $conversation->isRoom() ? $company->name : 'Private messages' }}</p>
        <h1 class="ask-title">{{ $name }}</h1>
        <p class="muted">
            @if ($conversation->isRoom())
                {{ trans_choice('{0} Nobody of the company is in the room yet|{1} :n person of the company is in the room|[2,*] :n people of the company are in the room', $people, ['n' => $people]) }}. Everyone in it reads what you write.
            @else
                Only you and {{ $name }} read this conversation.
            @endif
            Messages are kept for {{ \App\Chat\Messages::daysText($keepDays) }}, then deleted.
        </p>
    </div>
</div>

<section class="stack" aria-labelledby="messages-heading">
    <h2 id="messages-heading" class="visually-hidden">Messages</h2>
    @if ($earlier)
        <p><a href="{{ $here }}?before={{ $earlier }}#messages-heading"><x-icon name="arrow-left" />Earlier messages</a></p>
    @endif
    @unless ($newest)
        <p class="alert alert-info"><x-icon name="info" /><span>You are reading earlier messages. <a href="{{ $here }}#write">Go to the newest</a></span></p>
    @endunless
    <p class="card empty muted" data-messages-empty @if ($messages->isNotEmpty()) hidden @endif>No messages yet. Write the first one.</p>
    <ol class="list card discussion messages" aria-label="Messages, oldest first" @if ($messages->isEmpty()) hidden @endif
        @if ($newest) data-messages data-news="{{ route('messages.news', $conversation->id) }}" data-after="{{ $last }}" data-since="{{ $since }}"
            data-seconds="{{ \App\Chat\Messages::POLL_SECONDS }}" data-idle-minutes="{{ \App\Chat\Messages::IDLE_MINUTES }}" data-unread="{{ $unread }}" data-here="{{ $here }}" @endif>
        @foreach ($messages as $message)
            @include('messages._message', ['message' => $message])
        @endforeach
    </ol>
    @if ($newest)
        {{-- What the screen is doing, for everyone; what just arrived, for screen readers. --}}
        <p class="muted messages-status"><span data-messages-status>New messages do not appear by themselves here.</span> <a href="{{ $here }}#write" data-messages-check>Check for new messages</a></p>
        <p class="visually-hidden" role="status" aria-live="polite" data-messages-live></p>
    @endif
</section>

@if ($closed)
    <p class="alert alert-warning messages-write" id="write"><x-icon name="alert-triangle" /><span>{{ $closed }}</span></p>
@else
    {{-- The reminder of the plan (14.3), where people see it when they write. --}}
    <p class="alert alert-info"><x-icon name="info" /><span>Messages are for quick questions between colleagues. Do not write system designs, customer details or passwords here. Nothing written here goes into the knowledge base by itself.</span></p>
    <form class="card stack ask-form messages-write" id="write" method="post" action="{{ route('messages.store', $conversation->id) }}" novalidate>
        @csrf
        <div class="field">
            <label class="label" for="f-body">{{ $conversation->isRoom() ? 'Write to the room' : 'Write to '.$name }}</label>
            <textarea class="input" id="f-body" name="body" rows="3" maxlength="{{ \App\Chat\Messages::BODY_MAX }}" required aria-describedby="f-body-hint{{ $errors->has('body') ? ' f-body-error' : '' }}" @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
            <p class="hint" id="f-body-hint">
                Plain text, up to {{ number_format(\App\Chat\Messages::BODY_MAX) }} characters.
                @if ($conversation->isRoom())
                    To tell someone, write @ and their full name, for example @Sam Lee: they get a notification.
                @endif
                Paste the address of a Brain Bank page (a fact, a task, a discussion) and it becomes a link.
            </p>
            @error('body')
                <p class="field-error" id="f-body-error"><x-icon name="alert-circle" />{{ $message }}</p>
            @enderror
        </div>
        <div class="cluster">
            <button type="submit" class="btn"><x-icon name="forward" />Send</button>
        </div>
    </form>
@endif
@endsection
