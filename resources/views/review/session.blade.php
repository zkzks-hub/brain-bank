{{--
    Card session (B4), phone first: one card, what it rests on, and the decision.
    Three main actions fixed at the bottom on phones (Correct, Skip, More) with Approve on the lowest row;
    More holds Forward, Keep internal and Not true. Each step opens as a form under the card (no scripts).
    Every decision can be undone from the notice that follows it, or from the end of the session.
    A drafted answer is labelled Draft until a person approves it (system plan 9.2, AI output).
    A statement a colleague added shows who wrote it and their own words (review app, part 2).
--}}
@extends('layout')

@section('title', 'Review')

@section('body')
@php
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $isText = $card->isText();
    $isAdded = $card->kind === 'added';
    $gone = ! $isText && ! $fact;
    $here = fn (?string $step) => route('review.session', $step ? ['session' => $session, 'step' => $step] : $session);
    $sourceName = fn ($source) => \App\Models\CatalogSource::KINDS[$source?->kind ?? ''] ?? 'Source';
    $productName = fn ($p, $siteId) => $p ? ($p->title ?: '#'.$siteId).($p->sku ? ' · '.$p->sku : '') : 'Product #'.$siteId;
    $ask = match (true) {
        $gone => 'The fact behind this card is gone. Skip it: it leaves the queue when the cards are built again.',
        $isText && $card->question => \App\Knowledge\Questions::text((string) $card->question),
        $isAdded => 'A colleague added this. Is it right?',
        $card->kind === 'conflict' => 'The sources disagree. Is this the right value? If not, correct it.',
        default => 'Only the product page on the site says this. Is it right?',
    };
@endphp
<div class="focus">
    <header class="focus-bar">
        <a class="btn btn-ghost btn-icon" href="{{ route('review') }}"><x-icon name="x" /><span class="visually-hidden">Leave the session for now (it stays open)</span></a>
        <div class="focus-progress">
            <p class="focus-count"><strong>Card {{ $number }} of {{ $count }}</strong><span class="muted"> · about {{ $minutesLeft }} min left</span></p>
            <x-meter :parts="[
                ['value' => $session->decided, 'label' => 'done', 'class' => 'meter-a'],
                ['value' => max(0, $count - $session->decided), 'label' => 'to go', 'class' => 'meter-c'],
            ]" :label="$session->decided.' of '.$count.' cards done'" />
        </div>
        <form method="post" action="{{ route('review.end', $session) }}">
            @csrf
            <button type="submit" class="btn btn-ghost btn-sm">End</button>
        </form>
    </header>

    <main id="main" class="focus-main">
        @if ($last)
            <div class="toast" role="status">
                <x-icon name="check-circle" />
                <span>{{ session('status') }}</span>
                <form method="post" action="{{ route('review.undo', [$session, $last]) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-on-panel"><x-icon name="undo" />Undo</button>
                </form>
            </div>
        @elseif (session('status'))
            <p class="alert alert-info" role="status"><x-icon name="info" /><span>{{ session('status') }}</span></p>
        @endif
        @if ($errors->has('action'))
            <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('action') }}</span></p>
        @endif

        <article class="card review-card" aria-labelledby="statement">
            <div class="cluster">
                @if ($isAdded)
                    <span class="chip"><x-icon name="pencil" />Added by {{ $added['author'] }}</span>
                @elseif ($isText)
                    <span class="chip"><x-icon name="draft" />Draft</span>
                @elseif ($card->kind === 'conflict')
                    <span class="chip chip-warning"><x-icon name="scale" />Sources disagree</span>
                @else
                    <span class="chip"><x-icon name="info" />Only the product page</span>
                @endif
                <span class="chip chip-info" title="{{ $topics[$card->topic] ?? '' }}">{{ $card->topic }}<span class="visually-hidden">: {{ $topics[$card->topic] ?? '' }}</span></span>
                @if ($card->status === 'changed')
                    <span class="chip chip-warning"><x-icon name="alert-triangle" />Changed</span>
                @endif
            </div>
            <div class="stack-sm">
                <p class="eyebrow">{{ $family }}{{ $card->site_id ? ' · '.$productName($product, $card->site_id) : '' }}</p>
                @if ($isText)
                    <h1 id="statement" class="statement">{{ $card->statement }}</h1>
                @elseif ($fact)
                    <h1 id="statement" class="statement">{{ $fact->attribute }}: {{ $fact->current() }}</h1>
                    @if ($fact->isCorrected())
                        <p class="muted">Corrected earlier. The sources say {{ $fact->shown() }}.</p>
                    @endif
                @else
                    <h1 id="statement" class="statement">This fact is gone</h1>
                @endif
                <p class="muted">{{ $ask }}</p>
                @if ($card->status === 'changed' && $card->note)
                    <p class="hint">{{ $card->note }}</p>
                @endif
            </div>

            @if ($isAdded)
                <section class="stack-sm" aria-labelledby="sources">
                    <h2 id="sources" class="eyebrow">What it rests on</h2>
                    <figure class="source">
                        @if ($added['quote'])
                            <blockquote>{{ $added['quote'] }}</blockquote>
                        @endif
                        <figcaption>
                            <span>In {{ $added['author'] }}'s own words{{ $added['at'] ? ', '.$added['at']->format('j M Y') : '' }}</span>
                        </figcaption>
                    </figure>
                </section>
            @elseif ($rows)
                <section class="stack-sm" aria-labelledby="sources">
                    <h2 id="sources" class="eyebrow">{{ $isText ? 'What the answer rests on' : (count($rows) > 1 ? 'Sources' : 'Source') }}</h2>
                    @foreach ($rows as $row)
                        @php($disagrees = ! $isText && ! $row['agrees'])
                        <figure @class(['source', 'source-disagrees' => $disagrees])>
                            @if ($isText)
                                <p><strong>{{ $row['fact']->attribute }}: {{ $row['fact']->current() }}</strong> <span class="muted">({{ $productName($products[$row['fact']->site_id] ?? null, $row['fact']->site_id) }})</span></p>
                            @elseif ($row['statement'])
                                <p><strong>Says {{ \App\Models\Fact::join($row['statement']->value, $row['statement']->unit) }}</strong></p>
                            @endif
                            @if ($row['statement']?->quote)
                                <blockquote>{{ $row['statement']->quote }}</blockquote>
                            @endif
                            <figcaption>
                                @if ($disagrees)
                                    <span class="chip chip-warning"><x-icon name="alert-triangle" />Disagrees</span>
                                @endif
                                <span>{{ $sourceName($row['source']) }}{{ $row['source']?->host ? ' · '.$row['source']->host : '' }}{{ $row['statement']?->page ? ' · page '.$row['statement']->page : '' }}</span>
                                @if ($row['source']?->url)
                                    <a href="{{ $row['source']->url }}" target="_blank" rel="noopener noreferrer">Open<span class="visually-hidden"> the {{ mb_strtolower($sourceName($row['source'])) }} (opens a new tab)</span></a>
                                @endif
                            </figcaption>
                        </figure>
                    @endforeach
                </section>
            @elseif (! $gone)
                <p class="hint">No quote is left behind this card. Decide from what you know, or skip it.</p>
            @endif

            <p class="hint">
                @if ($session->on_behalf)
                    You review on the company's behalf: {{ $session->on_behalf_reason }}
                @elseif ($given)
                    Given to you{{ $giver ? ' by '.$giver : '' }}{{ $card->assign_note ? ': '.$card->assign_note : '.' }}
                @else
                    It reaches you for topic {{ $card->topic }}, {{ mb_strtolower($topics[$card->topic] ?? '') }}.
                @endif
            </p>
        </article>

        @if ($step === 'correct')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', [$session, $card]) }}" novalidate>
                @csrf
                <input type="hidden" name="action" value="correct">
                @if ($isText)
                    <h2>{{ $isAdded ? 'Correct the statement' : 'Correct the answer' }}</h2>
                    <div class="field">
                        <label class="label" for="statement-input">{{ $isAdded ? 'The statement as it should read' : 'The answer as it should read' }}</label>
                        <textarea class="input" id="statement-input" name="statement" rows="5" maxlength="{{ \App\Knowledge\Review::STATEMENT_MAX }}" @error('statement') aria-invalid="true" aria-describedby="statement-error" @enderror>{{ old('statement', $card->statement) }}</textarea>
                        @error('statement')
                            <p class="field-error" id="statement-error"><x-icon name="alert-circle" />{{ $message }}</p>
                        @enderror
                    </div>
                @else
                    <h2>Correct {{ mb_strtolower($fact->attribute) }}</h2>
                    @if ($choices)
                        <fieldset class="choice-list" @error('pick') aria-describedby="pick-error" @enderror>
                            <legend class="label">Which value is true</legend>
                            @foreach ($choices as $choice)
                                <label class="choice"><input type="radio" name="pick" value="{{ $choice['key'] }}" @checked(old('pick') === $choice['key'])>{{ $choice['label'] }} <span class="muted">({{ $choice['source'] }})</span></label>
                            @endforeach
                            <label class="choice"><input type="radio" name="pick" value="other" @checked(old('pick', 'other') === 'other')>Another value, typed below</label>
                        </fieldset>
                        @error('pick')
                            <p class="field-error" id="pick-error"><x-icon name="alert-circle" />{{ $message }}</p>
                        @enderror
                    @else
                        <input type="hidden" name="pick" value="other">
                    @endif
                    <div class="cluster">
                        <div class="field">
                            <label class="label" for="value-input">True value</label>
                            <input class="input" id="value-input" name="value" maxlength="500" value="{{ old('value', $fact->own_value ?? $fact->value) }}" @error('value') aria-invalid="true" aria-describedby="value-error" @enderror>
                        </div>
                        <div class="field">
                            <label class="label" for="unit-input">Unit <span class="muted">(optional)</span></label>
                            <input class="input" id="unit-input" name="unit" maxlength="40" value="{{ old('unit', $fact->own_value !== null ? $fact->own_unit : $fact->unit) }}">
                        </div>
                    </div>
                    @error('value')
                        <p class="field-error" id="value-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                @endif
                <div class="field">
                    <label class="label" for="why-input">What was wrong <span class="muted">{{ $isText ? '(optional)' : ($choices ? '(optional when you pick a source\'s value)' : '') }}</span></label>
                    <textarea class="input" id="why-input" name="why" rows="2" maxlength="{{ \App\Knowledge\Review::REASON_MAX }}" @error('why') aria-invalid="true" aria-describedby="why-error" @enderror>{{ old('why') }}</textarea>
                    @error('why')
                        <p class="field-error" id="why-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                    <p class="hint">Your correction carries your name. It never makes anything public.</p>
                </div>
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="check" />Save the correction</button>
                </div>
            </form>
        @elseif ($step === 'reject')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', [$session, $card]) }}" novalidate>
                @csrf
                <input type="hidden" name="action" value="reject">
                <h2>Not true</h2>
                <p class="muted">{{ $isText ? ($isAdded ? 'The statement is not used.' : 'The answer is not used.') : 'The fact is not used for this product.' }} If only a detail is wrong, correct it instead.</p>
                <div class="field">
                    <label class="label" for="why-input">Why it is not true</label>
                    <textarea class="input" id="why-input" name="why" rows="3" maxlength="{{ \App\Knowledge\Review::REASON_MAX }}" @error('why') aria-invalid="true" aria-describedby="why-error" @enderror>{{ old('why') }}</textarea>
                    @error('why')
                        <p class="field-error" id="why-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="x" />Not true</button>
                </div>
            </form>
        @elseif ($step === 'internal')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', [$session, $card]) }}" novalidate>
                @csrf
                <input type="hidden" name="action" value="internal">
                <h2>True, but keep it internal</h2>
                <p class="muted">Staff still see it. Customers and the public advisor never do.</p>
                <fieldset class="choice-list" @error('reason') aria-describedby="reason-error" @enderror>
                    <legend class="label">Why</legend>
                    @foreach ($internalReasons as $value => $name)
                        <label class="choice"><input type="radio" name="reason" value="{{ $value }}" @checked(old('reason') === $value)>{{ $name }}</label>
                    @endforeach
                </fieldset>
                @error('reason')
                    <p class="field-error" id="reason-error"><x-icon name="alert-circle" />{{ $message }}</p>
                @enderror
                <div class="field">
                    <label class="label" for="why-input">More detail <span class="muted">(needed for another reason)</span></label>
                    <textarea class="input" id="why-input" name="why" rows="2" maxlength="{{ \App\Knowledge\Review::REASON_MAX - 40 }}" @error('why') aria-invalid="true" aria-describedby="why-error" @enderror>{{ old('why') }}</textarea>
                    @error('why')
                        <p class="field-error" id="why-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
                    <button type="submit" class="btn"><x-icon name="lock" />Keep internal</button>
                </div>
            </form>
        @elseif ($step === 'forward')
            <form class="card sheet" id="step" method="post" action="{{ route('review.decide', [$session, $card]) }}" novalidate>
                @csrf
                <input type="hidden" name="action" value="forward">
                <h2>Forward this card</h2>
                @if ($reviewers->isEmpty())
                    <p class="muted">Nobody else in {{ $company->name }} reviews cards yet. Skip it instead.</p>
                @else
                    <fieldset class="choice-list" @error('to') aria-describedby="to-error" @enderror>
                        <legend class="label">Who should decide it</legend>
                        @foreach ($reviewers as $id => $person)
                            <label class="choice"><input type="radio" name="to" value="{{ $id }}" @checked((string) old('to') === (string) $id)>
                                <span>{{ $person['name'] }} <span class="muted">{{ $person['department'] ? '· '.$person['department'] : '' }}{{ in_array($card->topic, $person['own'], true) ? ' · holds '.$card->topic : '' }}</span></span></label>
                        @endforeach
                    </fieldset>
                    @error('to')
                        <p class="field-error" id="to-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                    <div class="field">
                        <label class="label" for="note-input">A note for them <span class="muted">(optional)</span></label>
                        <textarea class="input" id="note-input" name="note" rows="2" maxlength="{{ \App\Knowledge\Queue::NOTE_MAX }}" @error('note') aria-invalid="true" aria-describedby="note-error" @enderror>{{ old('note') }}</textarea>
                        @error('note')
                            <p class="field-error" id="note-error"><x-icon name="alert-circle" />{{ $message }}</p>
                        @enderror
                    </div>
                @endif
                <div class="sheet-actions">
                    <a class="btn btn-ghost" href="{{ $here(null) }}">Cancel</a>
                    @if ($reviewers->isNotEmpty())
                        <button type="submit" class="btn"><x-icon name="forward" />Forward</button>
                    @endif
                </div>
            </form>
        @elseif ($gone)
            <div class="action-bar" role="group" aria-label="Decide on this card">
                <form class="act-approve" method="post" action="{{ route('review.decide', [$session, $card]) }}">
                    @csrf
                    <button type="submit" name="action" value="skip" class="btn"><x-icon name="skip" />Skip</button>
                </form>
            </div>
        @else
            <div class="action-bar" role="group" aria-label="Decide on this card">
                <a class="btn btn-secondary" href="{{ $here('correct').'#step' }}"><x-icon name="pencil" />Correct</a>
                <form method="post" action="{{ route('review.decide', [$session, $card]) }}">
                    @csrf
                    <button type="submit" name="action" value="skip" class="btn btn-secondary"><x-icon name="skip" />Skip</button>
                </form>
                <details class="menu more-menu">
                    <summary class="btn btn-secondary">More<x-icon name="chevron-down" /></summary>
                    <div class="menu-panel">
                        <a class="menu-item" href="{{ $here('forward').'#step' }}"><x-icon name="forward" />Forward to someone</a>
                        <a class="menu-item" href="{{ $here('internal').'#step' }}"><x-icon name="lock" />True, keep internal</a>
                        <a class="menu-item" href="{{ $here('reject').'#step' }}"><x-icon name="x" />Not true</a>
                    </div>
                </details>
                <form class="act-approve" method="post" action="{{ route('review.decide', [$session, $card]) }}">
                    @csrf
                    <button type="submit" name="action" value="approve" class="btn"><x-icon name="check" />Approve</button>
                </form>
            </div>
        @endif
    </main>
</div>
@endsection
