{{--
    Messages (B12, system plan 14.3; docs/MESSAGES.md), phone first: the room, the person's private
    conversations with what is unread, and starting a conversation. For the company's CEOs and the
    Super Admin: the switch (off until one of them switches Messages on), who has which permission, and
    how many days messages are kept (a shorter period that would delete messages asks first).
--}}
@extends('shell')

@section('title', 'Messages')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Messages</h1>
        <p class="muted measure">One room for {{ $company->name }} and private messages between two colleagues, for quick questions. Text only. Nothing written here goes into the knowledge base by itself. Messages are kept for {{ \App\Chat\Messages::daysText($keepDays) }}, then deleted.</p>
    </div>
</div>

@if ($errors->has('messages'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('messages') }}</span></p>
@endif

@if (! $on)
    <p class="alert alert-info"><x-icon name="info" /><span>Messages are off for {{ $company->name }}. Nobody sees this screen except its CEOs and the Super Admin, until one of them switches Messages on below.</span></p>
@endif

@if ($canRoom)
    <section class="stack" aria-labelledby="room">
        <h2 id="room">The room</h2>
        <ul class="list card ask-list" role="list">
            <li class="row">
                <div class="row-main">
                    <a class="row-title" href="{{ route('messages.room') }}">The room of {{ $company->name }}</a>
                    <span class="row-meta">
                        @if ($room?->last_message_at)
                            Last message <time datetime="{{ $room->last_message_at->toIso8601String() }}">{{ \App\Chat\Messages::when($room->last_message_at, auth()->user()) }}</time>
                        @else
                            No messages yet
                        @endif
                    </span>
                </div>
                @if ($roomUnread > 0)
                    <span class="chip chip-brass">{{ \App\Chat\Messages::countLabel($roomUnread) }} unread</span>
                @endif
            </li>
        </ul>
    </section>
@endif

@if ($canDirect)
    <section class="stack" aria-labelledby="private">
        <div class="stack-sm">
            <h2 id="private">Private messages</h2>
            <p class="muted measure">Only you and the colleague you write to read a private conversation. Not the CEO, and not the Super Admin.</p>
        </div>
        @if ($conversations->isEmpty())
            <p class="muted">None yet. Choose a colleague below to start one.</p>
        @else
            <ul class="list card ask-list" role="list">
                @foreach ($conversations as $c)
                    <li class="row">
                        <div class="row-main">
                            <a class="row-title" href="{{ route('messages.show', $c['conversation']->id) }}">{{ $c['name'] }}</a>
                            <span class="row-meta">Last message <time datetime="{{ $c['conversation']->last_message_at->toIso8601String() }}">{{ \App\Chat\Messages::when($c['conversation']->last_message_at, auth()->user()) }}</time></span>
                        </div>
                        @if ($c['unread'] > 0)
                            <span class="chip chip-brass">{{ \App\Chat\Messages::countLabel($c['unread']) }} unread</span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($conversations->count() >= \App\Chat\Messages::LIST_MAX)
                <p class="muted">The latest {{ \App\Chat\Messages::LIST_MAX }} conversations are listed. To open an older one, choose the colleague below.</p>
            @endif
        @endif

        @if ($partners->isEmpty())
            <p class="muted">No colleague has private messages yet. A CEO gives the permission "Private messages" (C3) in People.</p>
        @else
            <form class="card stack ask-form" method="post" action="{{ route('messages.start') }}" novalidate>
                @csrf
                <div class="field">
                    <label class="label" for="f-person">Write to a colleague</label>
                    <select class="input" id="f-person" name="person" required aria-describedby="f-person-hint{{ $errors->has('person') ? ' f-person-error' : '' }}" @error('person') aria-invalid="true" @enderror>
                        <option value="">Choose a colleague</option>
                        @foreach ($partners as $p)
                            <option value="{{ $p['id'] }}" @selected((string) old('person') === (string) $p['id'])>{{ $p['name'] }}{{ $p['department'] ? ' · '.$p['department'] : '' }}</option>
                        @endforeach
                    </select>
                    <p class="hint" id="f-person-hint">The colleagues who have private messages. It opens your conversation with them, or starts one.</p>
                    @error('person')
                        <p class="field-error" id="f-person-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="cluster">
                    <button type="submit" class="btn"><x-icon name="messages" />Open the conversation</button>
                </div>
            </form>
        @endif
    </section>
@elseif ($on && auth()->user()->is_super_admin)
    <p class="alert alert-info"><x-icon name="info" /><span>Private messages are for {{ $company->name }}'s own people. The Super Admin has none and cannot open anyone's.</span></p>
@endif

@if ($canSwitch)
    <section class="card stack" aria-labelledby="switch">
        <h2 id="switch">Messages for {{ $company->name }}</h2>
        <p class="muted measure">While Messages are off, nobody but the CEOs and the Super Admin sees this screen. Once they are on, CEOs have the room and private messages, and each other person needs a permission that you give in People or in a department's starting permissions: <strong>Public room</strong> (C2) and <strong>Private messages</strong> (C3). Switching off hides everything and keeps the messages.</p>
        @if ($on)
            <p class="muted">Now: {{ trans_choice('{0} nobody is|{1} :n person is|[2,*] :n people are', $roomPeople, ['n' => $roomPeople]) }} in the room, and {{ trans_choice('{0} nobody has|{1} :n person has|[2,*] :n people have', $directPeople, ['n' => $directPeople]) }} private messages. <a href="{{ route('people') }}">Open People</a></p>
        @endif
        <form class="stack" method="post" action="{{ route('messages.setting') }}" novalidate>
            @csrf
            <fieldset class="choice-list" @error('messages') aria-invalid="true" @enderror>
                <legend class="label">Messages</legend>
                <label class="choice"><input type="radio" name="messages" value="off" @checked(! $on)>Off: no room and no private messages</label>
                <label class="choice"><input type="radio" name="messages" value="on" @checked($on)>On: the room and private messages, for the people who have the permission</label>
            </fieldset>
            <x-field name="days" label="Days a message is kept" type="number" :value="$keepDays" :required="true" inputmode="numeric" step="1"
                min="{{ \App\Chat\Messages::KEEP_DAYS[1] }}" max="{{ \App\Chat\Messages::KEEP_DAYS[2] }}"
                hint="Between {{ number_format(\App\Chat\Messages::KEEP_DAYS[1]) }} and {{ number_format(\App\Chat\Messages::KEEP_DAYS[2]) }} days, for the room and the private messages. Older messages are deleted every night, for everyone, and cannot be brought back. The activity log keeps how many were deleted, never what they said." />
            @error('sure')
                <div class="stack-sm" id="sure">
                    <p class="alert alert-warning" role="alert"><x-icon name="alert-triangle" /><span>{{ $message }}</span></p>
                    <label class="choice"><input type="checkbox" name="sure" value="{{ old('days') }}">Yes, delete them: keep messages for {{ \App\Chat\Messages::daysText((int) old('days')) }}</label>
                </div>
            @enderror
            <div><button type="submit" class="btn btn-secondary"><x-icon name="check" />Save</button></div>
        </form>
    </section>
@endif
@endsection
