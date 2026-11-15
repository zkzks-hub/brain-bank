{{--
    Ask (B11), phone first: a new question, the person's own conversations (latest first, older ones
    by page), and the questions they sent to the open board with where each stands. For the company's
    CEOs and the Super Admin: whether Ask may give answers from outside the knowledge base.
--}}
@extends('shell')

@section('title', 'Ask')

@section('content')
@php
    $stateChip = ['open' => ['chip-warning', 'On the open board'], 'answered' => ['chip-success', 'Answered'], 'dismissed' => ['', 'Marked as not a gap'], 'withdrawn' => ['', 'Taken back']];
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Ask</h1>
        <p class="muted measure">Ask about {{ $company->name }}'s products. Brain Bank answers from what your colleagues checked, shows where each sentence comes from, and says so when the knowledge has no answer yet. Only you see your conversations.</p>
    </div>
</div>

@if ($errors->has('general'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('general') }}</span></p>
@endif

@if ($canUse)
    @if ($families->isEmpty())
        <p class="alert alert-info"><x-icon name="info" /><span>{{ $company->name }} has no product families yet, so there is nothing to answer from. Ask again once the site has sent its catalog.</span></p>
    @else
        @include('ask._form', ['chat' => null])
    @endif

    <section class="stack" aria-labelledby="chats">
        <h2 id="chats">Your conversations</h2>
        @if ($chats->isEmpty())
            <p class="muted">{{ $paged ? 'No older conversations.' : 'None yet. Your first question starts one.' }}</p>
        @else
            <ul class="list card ask-list" role="list">
                @foreach ($chats as $c)
                    <li class="row">
                        <div class="row-main">
                            <a class="row-title" href="{{ route('ask.show', $c) }}">{{ $c->title }}</a>
                            <span class="row-meta">{{ trans_choice(':n question|:n questions', $c->turns, ['n' => $c->turns]) }} · <time datetime="{{ $c->last_at->toIso8601String() }}">{{ $c->last_at->format('j M Y, H:i') }}</time></span>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($older)
                <p><a href="{{ route('ask', ['before' => $older]) }}">Older conversations<x-icon name="arrow-right" /></a></p>
            @endif
        @endif
        @if ($paged)
            <p><a href="{{ route('ask') }}"><x-icon name="arrow-left" />Latest conversations</a></p>
        @endif
    </section>

    @if ($asked->isNotEmpty())
        <section class="stack" aria-labelledby="board">
            <div class="stack-sm">
                <h2 id="board">Your questions on the open board</h2>
                <p class="muted measure">Questions the knowledge had no answer to, that you sent to colleagues who add knowledge. You hear it when an answer to one is found true.</p>
            </div>
            <ul class="list card ask-list" role="list">
                @foreach ($asked as $q)
                    @php([$chipClass, $chipLabel] = $stateChip[$states[$q->id] ?? 'open'])
                    <li class="row">
                        <div class="row-main">
                            <span class="row-title asked-question">{{ $q->question }}</span>
                            <span class="row-meta">{{ $q->family?->name ?? 'A family no longer listed' }} · <time datetime="{{ $q->created_at->toIso8601String() }}">{{ $q->created_at->format('j M Y') }}</time></span>
                            <div class="cluster">
                                <span @class(['chip', $chipClass])>{{ $chipLabel }}</span>
                                @if (($states[$q->id] ?? 'open') === 'open')
                                    <form method="post" action="{{ route('ask.withdraw', $q) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-ghost btn-sm" aria-label="Take back: {{ \Illuminate\Support\Str::limit($q->question, 60) }}"><x-icon name="undo" />Take back</button>
                                    </form>
                                @endif
                            </div>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
@else
    <p class="alert alert-info"><x-icon name="info" /><span>Ask is for {{ $company->name }}'s own people (the switch "Use the AI chat", C1): it answers on each person's own settings and budget. Their conversations are theirs only. Here you decide whether it may give general answers.</span></p>
@endif

@if ($canSetGeneral)
    <section class="card stack" aria-labelledby="general">
        <h2 id="general">Answers from outside the knowledge base</h2>
        <p class="muted measure">When the knowledge has no answer, Ask can offer a general answer on request. It is always marked "Not from the knowledge base", has no sources and is not checked by your colleagues. It sends only the question and the person's earlier questions, never what the knowledge says, and counts against each person's budget.</p>
        <form class="stack" method="post" action="{{ route('ask.setting') }}">
            @csrf
            @method('put')
            <fieldset class="choice-list" @error('general') aria-invalid="true" @enderror>
                <legend class="label">General answers</legend>
                <label class="choice"><input type="radio" name="general" value="off" @checked(! $general)>Off: answers from the knowledge base only</label>
                <label class="choice"><input type="radio" name="general" value="on" @checked($general)>On: a person may ask for a general answer when the knowledge has none</label>
            </fieldset>
            <div><button type="submit" class="btn btn-secondary"><x-icon name="check" />Save</button></div>
        </form>
    </section>
@endif
@endsection
