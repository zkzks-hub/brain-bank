{{--
    Review card session (B4), phone first. One statement, its sources, and the decision.
    Three main actions (Approve, Correct, Skip) fixed at the bottom on phones, two more under "More".
    Every decision can be undone from the notice that follows it.
--}}
@extends('layout')

@section('title', 'Review')

@section('body')
@php
    $messages = [
        'approve' => 'Approved. +1 point.',
        'correct' => 'Correction sent for a second check. +10 points if it is accepted.',
        'skip' => 'Skipped. The card goes back to the queue.',
        'forward' => 'Forwarded to '.($last['to'] ?? 'the team').'.',
        'internal' => 'Kept internal. It will not reach the public advisor.',
    ];
@endphp
<div class="focus">
    <header class="focus-bar">
        <a class="btn btn-ghost btn-icon" href="{{ url('/') }}"><x-icon name="x" /><span class="visually-hidden">End the session</span></a>
        <div class="focus-progress">
            <p class="focus-count"><strong>Card {{ $number }} of {{ $count }}</strong><span class="muted"> · about {{ $minutesLeft }} min left</span></p>
            <x-meter :parts="[
                ['value' => $done, 'label' => 'decided', 'class' => 'meter-a'],
                ['value' => $count - $done, 'label' => 'to go', 'class' => 'meter-c'],
            ]" :label="$done.' of '.$count.' cards decided'" />
        </div>
        <span class="chip chip-brass"><x-icon name="award" />{{ $points }}<span class="visually-hidden"> points this session</span></span>
    </header>

    <main id="main" class="focus-main">
        @if ($last && isset($messages[$last['action']]))
            <div class="toast" role="status">
                <x-icon name="check-circle" />
                <span>{{ $messages[$last['action']] }}</span>
                <form method="post" action="{{ route('review.undo', $last['card']) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-on-panel"><x-icon name="undo" />Undo</button>
                </form>
            </div>
        @endif

        <article class="card review-card" aria-labelledby="statement">
            <div class="cluster">
                <span class="chip"><x-icon name="draft" />Draft</span>
                <span class="chip chip-info">{{ $card['topic'] }}</span>
            </div>
            <div class="stack-sm">
                <p class="eyebrow">Mount-On-Metal Tags · {{ $card['product'] }}</p>
                <h1 id="statement" class="statement">{{ $card['statement'] }}</h1>
                <p class="muted">{{ $card['ask'] }}</p>
            </div>

            <section class="stack-sm" aria-labelledby="sources">
                <h2 id="sources" class="eyebrow">{{ count($card['sources']) > 1 ? 'Sources' : 'Source' }}</h2>
                @foreach ($card['sources'] as $source)
                    <figure @class(['source', 'source-disagrees' => $source['disagrees'] ?? false])>
                        <blockquote>{{ $source['quote'] }}</blockquote>
                        <figcaption>
                            @if ($source['disagrees'] ?? false)
                                <span class="chip chip-warning"><x-icon name="alert-triangle" />Disagrees</span>
                            @endif
                            <span>{{ $source['where'] }} · fetched {{ $source['fetched'] }}</span>
                        </figcaption>
                    </figure>
                @endforeach
            </section>

            <p class="hint">Sent to you for {{ $card['routed'] }} topics in this family.</p>
        </article>

        @if ($step === 'correct')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', $number) }}">
                @csrf
                <input type="hidden" name="action" value="correct">
                <h2>Correct the statement</h2>
                <div class="field">
                    <label class="label" for="statement-input">Corrected statement</label>
                    <textarea class="input" id="statement-input" name="statement" rows="4" maxlength="2000" required @error('statement') aria-invalid="true" aria-describedby="statement-error" @enderror>{{ old('statement', $card['statement']) }}</textarea>
                    @error('statement')
                        <p class="field-error" id="statement-error"><x-icon name="alert-circle" />Write the corrected statement.</p>
                    @enderror
                </div>
                <div class="field">
                    <label class="label" for="why-input">What was wrong <span class="muted">(optional)</span></label>
                    <textarea class="input" id="why-input" name="why" rows="2" maxlength="2000">{{ old('why') }}</textarea>
                    <p class="hint">A second person checks the correction before it counts.</p>
                </div>
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ route('review', ['card' => $number]) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="check" />Send correction</button>
                </div>
            </form>
        @elseif ($step === 'forward')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', $number) }}">
                @csrf
                <input type="hidden" name="action" value="forward">
                <h2>Forward this card</h2>
                <fieldset class="choice-list" @error('to') aria-describedby="to-error" @enderror>
                    <legend class="label">Who should answer it</legend>
                    @foreach ($forwardTargets as $value => $name)
                        <label class="choice"><input type="radio" name="to" value="{{ $value }}" required @checked(old('to') === $value)>{{ $name }}</label>
                    @endforeach
                </fieldset>
                @error('to')
                    <p class="field-error" id="to-error"><x-icon name="alert-circle" />Choose who should answer it.</p>
                @enderror
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ route('review', ['card' => $number]) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="forward" />Forward</button>
                </div>
            </form>
        @elseif ($step === 'internal')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', $number) }}">
                @csrf
                <input type="hidden" name="action" value="internal">
                <h2>Keep this internal</h2>
                <p class="muted">Staff still see it. Customers and the public advisor never do.</p>
                <fieldset class="choice-list" @error('reason') aria-describedby="reason-error" @enderror>
                    <legend class="label">Why</legend>
                    @foreach ($internalReasons as $value => $name)
                        <label class="choice"><input type="radio" name="reason" value="{{ $value }}" required @checked(old('reason') === $value)>{{ $name }}</label>
                    @endforeach
                </fieldset>
                @error('reason')
                    <p class="field-error" id="reason-error"><x-icon name="alert-circle" />Choose a reason.</p>
                @enderror
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ route('review', ['card' => $number]) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="lock" />Keep internal</button>
                </div>
            </form>
        @else
            <div class="action-bar" role="group" aria-label="Decide on this card">
                <a class="btn btn-secondary" href="{{ route('review', ['card' => $number, 'step' => 'correct']).'#step' }}"><x-icon name="pencil" />Correct</a>
                <form method="post" action="{{ route('review.decide', $number) }}">
                    @csrf
                    <button type="submit" name="action" value="skip" class="btn btn-secondary"><x-icon name="skip" />Skip</button>
                </form>
                <details class="menu more-menu">
                    <summary class="btn btn-secondary">More<x-icon name="chevron-down" /></summary>
                    <div class="menu-panel">
                        <a class="menu-item" href="{{ route('review', ['card' => $number, 'step' => 'forward']).'#step' }}"><x-icon name="forward" />Forward to someone</a>
                        <a class="menu-item" href="{{ route('review', ['card' => $number, 'step' => 'internal']).'#step' }}"><x-icon name="lock" />Keep internal</a>
                    </div>
                </details>
                <form class="act-approve" method="post" action="{{ route('review.decide', $number) }}">
                    @csrf
                    <button type="submit" name="action" value="approve" class="btn"><x-icon name="check" />Approve</button>
                </form>
            </div>
        @endif
    </main>
</div>
@endsection
