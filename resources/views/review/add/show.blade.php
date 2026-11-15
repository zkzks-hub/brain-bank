{{--
    One text a person added (B5), phone first: being read (the page checks again by itself for a
    few minutes, and can be told to stop), waiting for AI or failed (try again, discard), ready
    (tick the statements to send, see the ones not taken and why), sent or discarded.
--}}
@extends('shell')

@section('title', 'Your text')

@if ($checking)
    @section('head')
        <meta http-equiv="refresh" content="{{ $checkSeconds }}">
    @endsection
@endif

@section('content')
@php
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $productName = fn (?int $siteId) => $siteId ? (($p = $products[$siteId] ?? null) ? ($p->title ?: '#'.$siteId).($p->sku ? ' · '.$p->sku : '') : 'Product #'.$siteId) : null;
    $kept = $statements->where('result', 'kept');
    $dropped = $statements->where('result', 'dropped');
    $about = $addition->question ? \App\Knowledge\Questions::text($addition->question) : 'Anything about the family';
@endphp
@if ($family)
    <a class="back-link" href="{{ route('review.families.show', $family) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
@else
    <a class="back-link" href="{{ route('review.added') }}"><x-icon name="arrow-left" />Your texts</a>
@endif
<div class="page-head">
    <div class="stack-sm">
        <h1>Your text</h1>
        <p class="muted">{{ $about }}{{ $addition->site_id ? ' · '.$productName($addition->site_id) : '' }} · <time datetime="{{ $addition->created_at->toIso8601String() }}">{{ $addition->created_at->format('j M Y, H:i') }}</time></p>
    </div>
    @include('review.add._status', ['status' => $addition->status])
</div>

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif
@if ($errors->has('keep'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('keep') }}</span></p>
@endif

@if ($addition->busy())
    <section class="card stack" aria-labelledby="reading">
        <h2 id="reading">Brain Bank is reading your text</h2>
        <p class="muted measure" role="status">It usually takes under a minute. {{ $checking ? 'This page checks again every '.$checkSeconds.' seconds.' : 'Check again in a moment.' }} You can leave: the result waits for you on the family page and in Your texts.</p>
        <div class="cluster">
            <a class="btn btn-secondary" href="{{ route('review.added.show', $addition) }}">Check now</a>
            @if ($checking)
                <a class="btn btn-ghost" href="{{ route('review.added.show', [$addition, 'wait' => 'off']) }}">Stop checking by itself</a>
            @endif
        </div>
    </section>
@elseif (in_array($addition->status, ['waiting', 'failed'], true))
    <section class="card stack" aria-labelledby="stopped">
        <h2 id="stopped">{{ $addition->status === 'waiting' ? 'It waits for AI' : 'It could not be read' }}</h2>
        <p class="alert {{ $addition->status === 'waiting' ? 'alert-warning' : 'alert-error' }}"><x-icon name="alert-triangle" /><span>{{ $addition->error ?: 'No reason was given.' }}</span></p>
        <p class="muted measure">
            @if ($addition->status === 'waiting')
                No AI model may read internal knowledge for {{ $company->name }} right now, or a budget or cap is used. Your text is kept. Ask the Super Admin, then try again.
            @else
                Your text is kept. Try again; if it fails again, tell the Super Admin.
            @endif
        </p>
        <div class="cluster">
            <form method="post" action="{{ route('review.added.again', $addition) }}">
                @csrf
                <button type="submit" class="btn">Try again</button>
            </form>
            <form method="post" action="{{ route('review.added.discard', $addition) }}">
                @csrf
                <button type="submit" class="btn btn-ghost">Discard</button>
            </form>
        </div>
    </section>
@elseif ($addition->status === 'ready')
    <form class="stack" method="post" action="{{ route('review.added.send', $addition) }}">
        @csrf
        <section class="card stack" aria-labelledby="check">
            <div class="stack-sm">
                <h2 id="check">Check the statements</h2>
                <p class="muted measure">
                    @if ($kept->isEmpty())
                        No statement could be taken from your text. See why below, then write it again more plainly.
                    @else
                        Untick any that does not say what you meant. Each one you send becomes a card for a colleague who holds its topic; it never comes back to you.
                    @endif
                </p>
            </div>
            @if ($kept->isNotEmpty())
                <fieldset class="split-fieldset">
                    <legend class="visually-hidden">Statements to send</legend>
                    <ul class="split-list" role="list">
                        @foreach ($kept as $s)
                            <li class="split-item">
                                <input class="pick" type="checkbox" name="keep[]" value="{{ $s->id }}" id="keep-{{ $s->id }}" @checked(old('keep') === null || in_array((string) $s->id, (array) old('keep'), true)) aria-describedby="keep-{{ $s->id }}-from">
                                <div class="split-body">
                                    <label for="keep-{{ $s->id }}">{{ $s->statement }}</label>
                                    <p class="split-quote" id="keep-{{ $s->id }}-from"><span class="visually-hidden">From your words: </span>{{ $s->quote }}</p>
                                    <span class="cluster">
                                        <span class="chip chip-info" title="{{ $topics[$s->topic] ?? '' }}">{{ $s->topic }}<span class="visually-hidden">: {{ $topics[$s->topic] ?? '' }}</span></span>
                                        @if ($s->site_id)
                                            <span class="chip">{{ $productName($s->site_id) }}</span>
                                        @endif
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </fieldset>
                @if ($reach)
                    <ul class="stack-sm hint" role="list">
                        @foreach ($reach as $topic => $where)
                            <li><strong>{{ $topic }}</strong>: {{ $where }}</li>
                        @endforeach
                    </ul>
                @endif
            @endif
            <div class="cluster">
                @if ($kept->isNotEmpty())
                    <button type="submit" class="btn"><x-icon name="check" />Send for review</button>
                @endif
                <button type="submit" class="btn btn-ghost" formaction="{{ route('review.added.discard', $addition) }}">Discard</button>
            </div>
        </section>
    </form>
@elseif ($addition->status === 'sent')
    <section class="card stack" aria-labelledby="sent">
        <h2 id="sent">Sent for review</h2>
        <p class="muted measure">{{ $addition->sent === 1 ? '1 statement waits' : $addition->sent.' statements wait' }} for a colleague. Once someone finds one true, it counts in what the company knows about the family.</p>
        <ul class="split-list" role="list">
            @foreach ($kept as $s)
                <li @class(['split-item', 'split-dropped' => ! $s->card_id])>
                    <div class="split-body">
                        <span>{{ $s->statement }}</span>
                        <span class="cluster">
                            <span class="chip chip-info">{{ $s->topic }}</span>
                            <span @class(['chip', 'chip-success' => $s->card_id])>{{ $s->card_id ? 'Sent' : 'Not sent' }}</span>
                        </span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@else
    <section class="card stack" aria-labelledby="discarded">
        <h2 id="discarded">Discarded</h2>
        <p class="muted">Nothing of this text went for review.</p>
    </section>
@endif

@if ($dropped->isNotEmpty())
    <section class="stack" aria-labelledby="dropped">
        <div class="stack-sm">
            <h2 id="dropped">Not taken</h2>
            <p class="muted measure">Brain Bank only keeps what your own words say. These were left out; write them again more plainly in a new text if they matter.</p>
        </div>
        <ul class="split-list" role="list">
            @foreach ($dropped as $s)
                <li class="split-item split-dropped">
                    <div class="split-body">
                        <span>{{ $s->statement }}</span>
                        <span class="chip chip-warning">{{ \App\Knowledge\Adding::REASONS[$s->reason] ?? $s->reason }}</span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif

<details class="card disclosure">
    <summary>What you wrote</summary>
    <p class="added-text">{{ $addition->text }}</p>
</details>

@if ($family && in_array($addition->status, ['sent', 'discarded'], true))
    <div class="cluster">
        <a class="btn btn-secondary" href="{{ route('review.add', $family) }}"><x-icon name="plus" />Add more</a>
    </div>
@endif
@endsection
