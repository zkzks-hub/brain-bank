{{--
    Discussion (B10, system plan 14.1; docs/WORK.md "Part 3"): the comment thread of a review card, a fact or a gap.
    What it is about, the comments (the newest page, oldest first; earlier ones behind a link), and the form:
    the comment, and the people to tell (only people who can see the thread). The author of a comment can
    add it to the knowledge (the Add form, prefilled), so it goes through normal review. No scripts.
--}}
@extends('shell')

@section('title', 'Discussion · '.$label)

@section('content')
@php
    $user = auth()->user();
    $ago = fn ($date) => $date->diffForHumans(['parts' => 1, 'syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE]);
    $here = route('discussions.show', [$type, $subject->getKey()]);
    $picked = array_map('intval', (array) old('mention', []));
@endphp
<div class="page-head">
    <div class="stack-sm">
        <p class="muted">{{ $label }}{{ $families->isNotEmpty() ? ' · '.$families->pluck('name')->join(', ') : '' }}</p>
        <h1>Discussion</h1>
    </div>
    @if ($open)
        <a class="btn btn-secondary" href="{{ $open[0] }}">{{ $open[1] }}<x-icon name="arrow-right" /></a>
    @endif
</div>

<section class="card stack-sm" aria-labelledby="about">
    <h2 id="about" class="eyebrow">What it is about</h2>
    <p class="task-title">{{ $title }}</p>
    @if ($subject instanceof \App\Models\Gap && $subject->kind === 'question' && $subject->detail)
        <p><strong>Missing:</strong> {{ $subject->detail }}</p>
    @endif
</section>

<section class="stack" aria-labelledby="comments">
    <h2 id="comments">Comments</h2>
    @if ($earlier)
        <p><a href="{{ route('discussions.show', [$type, $subject->getKey(), 'before' => $earlier]) }}#comments"><x-icon name="arrow-left" />Earlier comments</a></p>
    @endif
    @if ($comments->isEmpty())
        <div class="card empty"><p class="muted">No comments yet. Ask a question, or say what you know about it.</p></div>
    @else
        <ol class="list card discussion" aria-label="Comments, oldest first">
            @foreach ($comments as $comment)
                <li id="comment-{{ $comment->id }}" class="stack-sm">
                    <p class="row-meta">
                        <strong class="comment-author">{{ $comment->author?->is_super_admin ? 'Super Admin' : ($comment->author?->name ?? 'A former colleague') }}</strong>
                        · <time datetime="{{ $comment->created_at->toIso8601String() }}" title="{{ $comment->created_at->format('j M Y, H:i') }} UTC">{{ $ago($comment->created_at) }} ago</time>
                    </p>
                    @if ($comment->isRemoved())
                        <p class="muted"><em>Removed{{ (int) $comment->removed_by === (int) $comment->user_id ? ' by the person who wrote it' : ($comment->remover ? ' by '.($comment->remover->is_super_admin ? 'the Super Admin' : $comment->remover->name) : '') }}.</em></p>
                    @else
                        <p class="comment-body">{{ $comment->body }}</p>
                        @if ($comment->mentioned->isNotEmpty())
                            <p class="row-meta">Told: {{ $comment->mentioned->pluck('name')->join(', ') }}</p>
                        @endif
                        @if ($comment->addition_id)
                            <p class="cluster"><span class="chip chip-success">Added to the knowledge</span>
                                @if ((int) $comment->user_id === $user->id)
                                    <a href="{{ route('review.added.show', $comment->addition_id) }}">See your text</a>
                                @endif
                            </p>
                        @endif
                        <div class="cluster">
                            @if ($canAdd && \App\Work\Discussions::canAddAsKnowledge($comment, $user, $company))
                                @foreach ($families as $family)
                                    <a class="btn btn-secondary btn-sm" href="{{ route('review.add', ['family' => $family->id, 'comment' => $comment->id] + $addContext) }}"><x-icon name="pencil" />Add to the knowledge{{ $families->count() > 1 ? ' of '.$family->name : '' }}</a>
                                @endforeach
                            @endif
                            @if (\App\Work\Discussions::canRemove($comment, $user, $company))
                                <form method="post" action="{{ route('discussions.remove', $comment->id) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-ghost btn-sm"><x-icon name="x" />Remove<span class="visually-hidden"> this comment</span></button>
                                </form>
                            @endif
                        </div>
                    @endif
                </li>
            @endforeach
        </ol>
    @endif
    @if ($paged)
        <p><a href="{{ $here }}#comments">The newest comments<x-icon name="arrow-right" /></a></p>
    @endif
</section>

<form class="card stack" id="write" method="post" action="{{ route('discussions.store', [$type, $subject->getKey()]) }}" novalidate>
    @csrf
    <h2>Write a comment</h2>
    @if ($errors->any())
        <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
    @endif
    <div class="field">
        <label class="label" for="f-body">Your comment</label>
        <textarea class="input" id="f-body" name="body" rows="5" maxlength="{{ \App\Work\Discussions::BODY_MAX }}" aria-describedby="f-body-hint{{ $errors->has('body') ? ' f-body-error' : '' }}" @error('body') aria-invalid="true" @enderror>{{ old('body') }}</textarea>
        <p class="hint" id="f-body-hint">Up to {{ number_format(\App\Work\Discussions::BODY_MAX) }} characters. Write @ and a colleague's full name to tell them, or tick them below. Leave out prices, a customer's settings and system designs.</p>
        @error('body')
            <p class="field-error" id="f-body-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>
    @if ($people->isNotEmpty())
        <fieldset class="choice-list" @error('mention') aria-describedby="mention-error" @enderror>
            <legend class="label">Tell <span class="muted">(optional, at most {{ \App\Work\Discussions::MENTIONS_MAX }})</span></legend>
            <p class="hint">They get a notification. Only people who can see this discussion are listed.</p>
            <div class="choice-grid">
                @foreach ($people as $id => $person)
                    <label class="choice"><input type="checkbox" name="mention[]" value="{{ $id }}" @checked(in_array($id, $picked, true))>
                        <span>{{ $person['name'] }}@if ($person['department'])<span class="muted"> · {{ $person['department'] }}</span>@endif</span></label>
                @endforeach
            </div>
        </fieldset>
        @error('mention')
            <p class="field-error" id="mention-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    @endif
    <p class="muted measure">Everyone who can see {{ $label === 'Fact' ? 'this fact' : 'it' }} reads the discussion. Nothing written here reaches the knowledge by itself: the person who wrote a comment can add it to the knowledge, and a colleague then reviews it.</p>
    <div class="cluster">
        <button type="submit" class="btn"><x-icon name="chat" />Add comment</button>
    </div>
</form>
@endsection
