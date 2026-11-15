{{--
    End of a review session: what was decided, each decision with Undo (while nothing changed since),
    and another session when more cards wait. No streaks, no pressure (system plan 9.2, "Progress").
--}}
@extends('layout')

@section('title', 'Session done')

@section('body')
@php
    $why = \App\Models\ReviewSession::END_REASONS[$session->end_reason] ?? null;
    $decided = $counts->except('skip')->sum();
    $labels = ['approve' => 'Approved', 'correct' => 'Corrected', 'reject' => 'Not true', 'internal' => 'Kept internal', 'forward' => 'Forwarded', 'skip' => 'Skipped'];
    $title = function ($card) {
        if (! $card) {
            return 'A card that is gone';
        }
        if ($card->kind === 'draft') {
            return $card->final_statement ?: $card->statement;
        }

        return $card->fact ? $card->fact->attribute.': '.$card->fact->current() : 'A fact that is gone';
    };
@endphp
<div class="focus">
    <main id="main" class="focus-main focus-main--centred">
        @if (session('status'))
            <p class="alert alert-info" role="status"><x-icon name="info" /><span>{{ session('status') }}</span></p>
        @endif
        <section class="card summary stack-lg" aria-labelledby="done">
            <span class="summary-mark"><x-icon name="check-circle" /></span>
            <div class="stack-sm">
                <h1 id="done">Session done</h1>
                <p class="muted">
                    {{ $decided === 0 ? 'No card decided' : $decided.' '.($decided === 1 ? 'card' : 'cards').' decided' }}{{ $counts['skip'] ? ', '.$counts['skip'].' skipped' : '' }}, in about {{ max(1, $session->minutes()) }} min.
                    @if ($why && $session->end_reason !== 'stopped')
                        {{ $why }}.
                    @endif
                </p>
            </div>
            <dl class="summary-counts">
                @foreach ($labels as $action => $label)
                    @if ($counts[$action] || in_array($action, ['approve', 'correct'], true))
                        <div><dt>{{ $label }}</dt><dd>{{ $counts[$action] }}</dd></div>
                    @endif
                @endforeach
            </dl>
            @if ($decided > 0)
                <p class="muted">What you approved and corrected carries your name. Nothing becomes public from a review.</p>
            @endif
            <div class="cluster">
                @if ($more > 0)
                    <form method="post" action="{{ route('review.start') }}">
                        @csrf
                        @if ($session->catalog_family_id)
                            <input type="hidden" name="family" value="{{ $session->catalog_family_id }}">
                        @endif
                        @if ($onBehalf)
                            <input type="hidden" name="reason" value="{{ $session->on_behalf_reason }}">
                        @endif
                        <button type="submit" class="btn">Another session<span class="visually-hidden">, {{ $more }} {{ $more === 1 ? 'card waits' : 'cards wait' }}</span><x-icon name="arrow-right" /></button>
                    </form>
                @endif
                <a @class(['btn', 'btn-secondary' => $more > 0]) href="{{ route('review') }}">Back to Review</a>
            </div>
        </section>

        @if ($decisions->isNotEmpty())
            <section class="card stack" aria-labelledby="decisions">
                <h2 id="decisions">Your decisions</h2>
                <ul class="list">
                    @foreach ($decisions as $decision)
                        <li class="row row-with-action">
                            <div class="row-main">
                                <span class="row-title">{{ $title($cards[$decision->card_id] ?? null) }}</span>
                                <span class="row-meta">
                                    {{ $decision->undone_at ? 'Undone' : $decision->label() }}{{ $decision->reason ? ': '.$decision->reason : '' }}
                                </span>
                            </div>
                            @unless ($decision->undone_at)
                                <form method="post" action="{{ route('review.undo', [$session, $decision]) }}">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-secondary"><x-icon name="undo" />Undo<span class="visually-hidden">: {{ $title($cards[$decision->card_id] ?? null) }}</span></button>
                                </form>
                            @endunless
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </main>
</div>
@endsection
