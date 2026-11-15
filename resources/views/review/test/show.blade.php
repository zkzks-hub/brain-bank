{{--
    One test question (B6), phone first: the customer's question; the answer chosen (the latest by
    default) while it is answered (the page checks again by itself for a few minutes), waiting for
    AI or failed (try again), or done: its sentences, each with the sources it rests on, what the
    check removed, the sources, and the rating. Then Ask again, earlier answers, and Take out.
--}}
@extends('shell')

@section('title', 'Test question')

@if ($checking)
    @section('head')
        <meta http-equiv="refresh" content="{{ $checkSeconds }}">
    @endsection
@endif

@section('content')
@php
    $sources = collect($run?->sources ?? [])->keyBy('ref');
    $sentences = $run?->sentences ?? [];
    $removed = $run?->removed ?? [];
    // Sources numbered in the order the answer first cites them.
    $numbers = [];
    foreach ($sentences as $sentence) {
        foreach ($sentence['sources'] as $ref) {
            $numbers[$ref] ??= count($numbers) + 1;
        }
    }
    $cited = collect($numbers)->keys()->map(fn ($ref) => $sources[$ref] ?? null)->filter();
    $unused = $sources->reject(fn ($s, $ref) => isset($numbers[$ref]));
    $staffOnly = fn (array $sentence) => collect($sentence['sources'])->contains(fn ($ref) => ! ($sources[$ref]['public'] ?? false));
    $anyStaffOnly = collect($sentences)->contains($staffOnly);
    $typeLabel = ['spec' => 'Specification', 'answer' => 'Answer found true'];
    $name = fn (?int $id) => $id ? ($names[$id] ?? 'A former colleague') : null;
@endphp
@if ($family)
    <a class="back-link" href="{{ route('review.test', $family) }}"><x-icon name="arrow-left" />Test {{ $family->name }}</a>
@else
    <a class="back-link" href="{{ route('review.tests') }}"><x-icon name="arrow-left" />Test questions</a>
@endif
<div class="page-head">
    <div class="stack-sm">
        <h1>Test question</h1>
        <p class="muted">{{ $family?->name ?? 'A family no longer listed' }}{{ $product ? ' · '.($product->title ?: '#'.$case->site_id).($product->sku ? ' · '.$product->sku : '') : '' }} · asked by {{ $name($case->asked_by) }}, <time datetime="{{ $case->created_at->toIso8601String() }}">{{ $case->created_at->format('j M Y') }}</time></p>
    </div>
    @include('review.test._state', ['status' => $run?->status, 'rating' => $case->rating])
</div>

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif
@if ($errors->has('question'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('question') }}</span></p>
@endif
@if ($case->removed())
    <p class="alert alert-warning"><x-icon name="info" /><span>Taken out of the test set on {{ $case->removed_at->format('j M Y') }}. Its answers stay here for the record.</span></p>
@endif

<section class="card stack-sm" aria-labelledby="asked">
    <h2 id="asked" class="label">The customer asks</h2>
    <p class="test-question">{{ $case->question }}</p>
</section>

@if (! $run)
    <p class="muted">No answer yet.</p>
@elseif ($run->busy())
    <section class="card stack" aria-labelledby="answering">
        <h2 id="answering">Brain Bank is answering</h2>
        <p class="muted measure" role="status">It usually takes under half a minute. {{ $checking ? 'This page checks again every '.$checkSeconds.' seconds.' : 'Check again in a moment.' }} You can leave: the answer waits for you in Test questions.</p>
        <div class="cluster">
            <a class="btn btn-secondary" href="{{ route('review.tests.show', [$case->id, 'run' => $run->id]) }}">Check now</a>
            @if ($checking)
                <a class="btn btn-ghost" href="{{ route('review.tests.show', [$case->id, 'run' => $run->id, 'wait' => 'off']) }}">Stop checking by itself</a>
            @endif
        </div>
    </section>
@elseif (in_array($run->status, ['waiting', 'failed'], true))
    <section class="card stack" aria-labelledby="stopped">
        <h2 id="stopped">{{ $run->status === 'waiting' ? 'It waits for AI' : 'It could not be answered' }}</h2>
        <p class="alert {{ $run->status === 'waiting' ? 'alert-warning' : 'alert-error' }}"><x-icon name="alert-triangle" /><span>{{ $run->error ?: 'No reason was given.' }}</span></p>
        <p class="muted measure">
            @if ($run->status === 'waiting')
                No AI model may read internal knowledge for {{ $company->name }} right now, or a budget or cap is used. The question is kept. Ask the Super Admin, then try again.
            @else
                The question is kept. Try again; if it fails again, tell the Super Admin.
            @endif
        </p>
        @if ($canRetry)
            <form method="post" action="{{ route('review.answers.retry', $run->id) }}">
                @csrf
                <button type="submit" class="btn">Try again</button>
            </form>
        @endif
    </section>
@else
    <section class="stack" aria-labelledby="answer">
        <div class="stack-sm">
            <h2 id="answer">The answer</h2>
            <p class="muted">Answered {{ $run->done_at ? $run->done_at->format('j M Y, H:i') : '' }}{{ $run->user_id !== $case->asked_by ? ', asked again by '.$name($run->user_id) : '' }}.</p>
        </div>
        @if (! $run->answered)
            <p class="alert alert-warning"><x-icon name="gap" /><span>{{ $sentences === [] ? 'What your colleagues checked does not answer this question.' : 'What your colleagues checked answers only part of this question.' }}</span></p>
        @endif
        @if ($sentences !== [])
            <div class="card stack-sm test-answer">
                @foreach ($sentences as $sentence)
                    <p>
                        {{ $sentence['text'] }}
                        @foreach ($sentence['sources'] as $ref)
                            <a class="cite" href="#src-{{ $ref }}" aria-label="Source {{ $numbers[$ref] }}">{{ $numbers[$ref] }}</a>
                        @endforeach
                        @if ($staffOnly($sentence))
                            <span class="chip"><x-icon name="lock" />Staff only</span>
                        @endif
                    </p>
                @endforeach
            </div>
        @endif
        @if ($run->missing)
            <p><strong>What would be needed:</strong> {{ $run->missing }} <span class="muted">(as the AI put it)</span></p>
        @endif
        <div class="cluster">
            @if ($run->handoff)
                <span class="chip chip-brass"><x-icon name="forward" />The advisor would hand this to an engineer</span>
            @endif
            @if ($anyStaffOnly)
                <span class="chip"><x-icon name="lock" />Uses staff-only knowledge</span>
            @endif
        </div>
        @if ($anyStaffOnly)
            <p class="hint measure">Sentences marked Staff only rest on knowledge that is not public. The public advisor will only say what rests on public facts.</p>
        @endif
        @if ($removed !== [])
            <details class="card disclosure">
                <summary>Removed by the check ({{ count($removed) }})</summary>
                <p class="muted measure">Every sentence must rest on a source it was given, with the same figures. These did not, so a customer would never see them.</p>
                <ul class="split-list" role="list">
                    @foreach ($removed as $r)
                        <li class="split-item split-dropped">
                            <div class="split-body">
                                <span>{{ $r['text'] }}</span>
                                <span class="chip chip-warning">{{ \App\Knowledge\Testing::REASONS[$r['reason']] ?? $r['reason'] }}</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    @if ($cited->isNotEmpty())
        <section class="stack" aria-labelledby="sources">
            <h2 id="sources">Sources</h2>
            <ol class="source-list" role="list">
                @foreach ($cited as $s)
                    <li id="src-{{ $s['ref'] }}" class="card stack-sm">
                        <span class="cluster">
                            <span class="source-number" aria-hidden="true">{{ $numbers[$s['ref']] }}</span>
                            <span class="visually-hidden">Source {{ $numbers[$s['ref']] }}:</span>
                            <span class="chip chip-info">{{ $typeLabel[$s['type']] ?? $s['type'] }}</span>
                            <span @class(['chip', 'chip-success' => $s['public']])>@if (! $s['public'])<x-icon name="lock" />@endif{{ $s['public'] ? 'Public' : 'Staff only' }}</span>
                        </span>
                        <span>
                            @if ($factLinks && $s['type'] === 'spec')
                                <a href="{{ route('knowledge.facts.show', $s['id']) }}">{{ $s['text'] }}</a>
                            @else
                                {{ $s['text'] }}
                            @endif
                        </span>
                        @if ($s['type'] === 'answer')
                            <span class="row-meta">{{ $s['label'] }}</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        </section>
    @endif
    @if ($unused->isNotEmpty())
        <details class="card disclosure">
            <summary>Also given, not used ({{ $unused->count() }})</summary>
            <p class="muted measure">What Brain Bank found closest to the question and gave the AI. If the right answer is among these, rate the answer incomplete.</p>
            <ul class="answer-list" role="list">
                @foreach ($unused as $s)
                    <li>{{ $s['text'] }} <span class="muted">· {{ $typeLabel[$s['type']] ?? $s['type'] }}{{ $s['public'] ? ', public' : ', staff only' }}</span></li>
                @endforeach
            </ul>
        </details>
    @elseif ($sources->isEmpty())
        <p class="muted measure">Nothing checked could be given to the AI: no specification of {{ $product ? 'this product' : 'this family' }} is approved and no answer to its family questions is found true yet.</p>
    @endif

    <section class="card stack" aria-labelledby="rating">
        <h2 id="rating">Your rating</h2>
        @if ($canRate)
            <form class="stack" method="post" action="{{ route('review.answers.rate', $run->id) }}" novalidate>
                @csrf
                <fieldset class="choice-list" @error('rating') aria-invalid="true" aria-describedby="rating-error" @enderror>
                    <legend class="label">Would you give a customer this answer?</legend>
                    @foreach (['right' => 'Right: I would say the same', 'incomplete' => 'Incomplete: true, but something important is missing', 'wrong' => 'Wrong: it says something that is not true'] as $key => $text)
                        <label class="choice"><input type="radio" name="rating" value="{{ $key }}" @checked(old('rating', $run->rating) === $key)>{{ $text }}</label>
                    @endforeach
                </fieldset>
                @error('rating')
                    <p class="field-error" id="rating-error"><x-icon name="alert-circle" />{{ $message }}</p>
                @enderror
                <div class="field">
                    <label class="label" for="f-note">What is wrong or missing <span class="muted">(needed for incomplete and wrong)</span></label>
                    <textarea class="input" id="f-note" name="note" rows="3" maxlength="{{ \App\Knowledge\Testing::NOTE_MAX }}" aria-describedby="f-note-hint{{ $errors->has('note') ? ' f-note-error' : '' }}" @error('note') aria-invalid="true" @enderror>{{ old('note', $run->note) }}</textarea>
                    <p class="hint" id="f-note-hint">What a right answer would say. It becomes a gap of the family, so a colleague can add what is missing.</p>
                    @error('note')
                        <p class="field-error" id="f-note-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div><button type="submit" class="btn"><x-icon name="check" />{{ $run->rating ? 'Change the rating' : 'Save the rating' }}</button></div>
            </form>
        @elseif ($run->rating)
            <p>@include('review.test._state', ['status' => 'done', 'rating' => $run->rating]) by {{ $name($run->rated_by) }}{{ $run->rated_at ? ', '.$run->rated_at->format('j M Y') : '' }}</p>
            @if ($run->note)
                <p class="test-note">{{ $run->note }}</p>
            @endif
        @else
            <p class="muted">Not rated yet. {{ $name($run->user_id) }} asked for this answer and rates it.</p>
        @endif
    </section>
@endif

@if ($canAgain || $canRemove)
    <div class="cluster">
        @if ($canAgain)
            <form method="post" action="{{ route('review.tests.again', $case->id) }}">
                @csrf
                <button type="submit" class="btn btn-secondary"><x-icon name="undo" />Ask again</button>
            </form>
        @endif
        @if ($canRemove)
            <details class="disclosure">
                <summary>Take it out of the test set</summary>
                <form class="stack-sm" method="post" action="{{ route('review.tests.remove', $case->id) }}">
                    @csrf
                    <p class="hint measure">For a question asked by mistake. It is no longer answered, rated or counted; its answers stay here.</p>
                    <div><button type="submit" class="btn btn-ghost btn-sm"><x-icon name="x" />Take it out</button></div>
                </form>
            </details>
        @endif
    </div>
    @if ($canAgain)
        <p class="hint">Ask again after your colleagues checked more: the new answer uses what is known then, and the earlier ones stay below.</p>
    @endif
@endif

@if ($runs->count() > 1)
    <section class="stack" aria-labelledby="earlier">
        <h2 id="earlier">All answers to this question</h2>
        <ul class="list card" role="list">
            @foreach ($runs as $r)
                <li class="row row-with-action">
                    <div class="row-main">
                        @if ($run && $r->id === $run->id)
                            <span class="row-title" aria-current="true">This answer</span>
                        @else
                            <a class="row-title" href="{{ route('review.tests.show', [$case->id, 'run' => $r->id]) }}"><time datetime="{{ $r->created_at->toIso8601String() }}">{{ $r->created_at->format('j M Y, H:i') }}</time></a>
                        @endif
                        <span class="row-meta">{{ $name($r->user_id) }}{{ $r->status === 'done' ? ($r->answered ? ' · answered' : ' · not answered') : '' }}</span>
                    </div>
                    @include('review.test._state', ['status' => $r->status, 'rating' => $r->rating])
                </li>
            @endforeach
        </ul>
    </section>
@endif
@endsection
