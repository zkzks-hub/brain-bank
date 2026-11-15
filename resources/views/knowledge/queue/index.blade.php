{{-- Knowledge desk: the review queue of the company (S6 part 3, plan A10; docs/KNOWLEDGE.md "Knowledge desk, part 3"). Every waiting card by person, family or topic, and giving cards to one person ($canAssign: Super Admin, CEO, C4). --}}
@extends('shell')

@section('title', 'Review queue')

@section('content')
@php
    $topics = \App\Access\Permissions::GROUPS['topics'][2];
    $link = fn (array $extra = []) => route('knowledge.queue', array_filter(array_merge($here, $extra), fn ($v) => $v !== null));
    $groupTabs = ['person' => 'By person', 'family' => 'By family', 'topic' => 'By topic'];
    $groupHead = ['person' => 'Person', 'family' => 'Family', 'topic' => 'Topic'][$filter['group']];
    $familyNames = $families->pluck('name', 'id');
    $holders = $reviewers->keys()->all();
    $filtered = array_filter(['family' => $filter['family'], 'topic' => $filter['topic'], 'kind' => $filter['kind'], 'person' => $filter['person']], fn ($v) => $v !== null);
    $personName = is_int($filter['person']) ? ($reviewers[$filter['person']]['name'] ?? null) : null;
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Review queue</h1>
        <p class="muted measure">Every card that waits for a person in {{ $company->name }}, across the product families: facts whose sources disagree first, then drafted answers, then claims only the product page makes. A card reaches the people who hold its topic, unless it is given to one person.</p>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></div>
@endif
@if ($reviewers->isEmpty())
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>Nobody in {{ $company->name }} can review cards yet.</strong> Give someone the switch "Review cards in my topics" (R1) on People; the cards wait until then.</span></p>
@endif

<section class="stack" aria-labelledby="groups">
    <div class="card-head">
        <h2 id="groups">Who has what</h2>
    </div>
    <nav class="subnav subnav-wrap" aria-label="Group the queue">
        @foreach ($groupTabs as $key => $label)
            <a href="{{ $link(['group' => $key === 'person' ? null : $key]) }}" @if ($filter['group'] === $key) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    @if ($groups === [])
        <div class="card empty"><p class="muted">No card waits{{ $filtered ? ' with these filters' : '' }}.</p></div>
    @else
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">Waiting cards {{ strtolower($groupTabs[$filter['group']]) }}</caption>
                <thead>
                    <tr>
                        <th scope="col">{{ $groupHead }}</th>
                        <th scope="col" class="num">Waiting</th>
                        <th scope="col" class="num">Changed</th>
                        @if ($filter['group'] === 'person')
                            <th scope="col" class="num">Given to them</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($groups as $row)
                        <tr>
                            <th scope="row">
                                <a href="{{ $link($row['filter']) }}">{{ $row['label'] }}</a>
                                @if ($row['sub'])
                                    <span class="row-meta cell-sub">{{ $row['sub'] }}</span>
                                @endif
                            </th>
                            <td class="num">{{ number_format($row['waiting']) }}</td>
                            <td class="num">{{ $row['changed'] === null ? '' : number_format($row['changed']) }}</td>
                            @if ($filter['group'] === 'person')
                                <td class="num">{{ $row['given'] === null ? '' : number_format($row['given']) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($filter['group'] === 'person')
            <p class="row-meta measure">A person's waiting cards are the ones given to them plus the ones of their topics nobody holds, so a card can count for several people. About 45 seconds of review each.</p>
        @endif
    @endif
</section>

<section class="stack" aria-labelledby="list">
    <h2 id="list">{{ $personName ? 'Waiting for '.$personName : ($filter['person'] === 'none' ? 'Not given to anyone' : 'Cards') }}</h2>
    <form class="card filters" method="get" action="{{ route('knowledge.queue') }}" aria-label="Filter the cards">
        @if ($filter['show'] !== 'waiting')
            <input type="hidden" name="show" value="{{ $filter['show'] }}">
        @endif
        @if ($filter['group'] !== 'person')
            <input type="hidden" name="group" value="{{ $filter['group'] }}">
        @endif
        <div class="field">
            <label class="label" for="f-family">Family</label>
            <select class="input" id="f-family" name="family">
                <option value="">Every family</option>
                @foreach ($families as $family)
                    <option value="{{ $family->id }}" @selected($filter['family'] === $family->id)>{{ $family->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-topic">Topic</label>
            <select class="input" id="f-topic" name="topic">
                <option value="">Every topic</option>
                @foreach ($topics as $t => $label)
                    <option value="{{ $t }}" @selected($filter['topic'] === $t)>{{ $t }} {{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-kind">Kind</label>
            <select class="input" id="f-kind" name="kind">
                <option value="">Every kind</option>
                @foreach (\App\Models\Card::KINDS as $k => $label)
                    <option value="{{ $k }}" @selected($filter['kind'] === $k)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-person">Waiting for</label>
            <select class="input" id="f-person" name="person">
                <option value="">Anyone</option>
                <option value="none" @selected($filter['person'] === 'none')>Not given to anyone</option>
                @foreach ($reviewers as $id => $r)
                    <option value="{{ $id }}" @selected($filter['person'] === $id)>{{ $r['name'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="f-order">Order</label>
            <select class="input" id="f-order" name="order">
                <option value="queue" @selected($filter['order'] === 'queue')>Queue order</option>
                <option value="oldest" @selected($filter['order'] === 'oldest')>Oldest first</option>
            </select>
        </div>
        <div class="cluster">
            <button type="submit" class="btn btn-secondary">Show</button>
            @if ($filtered || $filter['order'] !== 'queue')
                <a class="btn btn-ghost" href="{{ route('knowledge.queue', array_filter(['show' => $filter['show'] === 'waiting' ? null : $filter['show'], 'group' => $filter['group'] === 'person' ? null : $filter['group']])) }}">Clear</a>
            @endif
        </div>
    </form>

    <nav class="subnav subnav-wrap" aria-label="Show">
        <a href="{{ $link(['show' => null]) }}" @if ($filter['show'] === 'waiting') aria-current="page" @endif>In the queue {{ number_format($counts['waiting']) }}</a>
        <a href="{{ $link(['show' => 'changed']) }}" @if ($filter['show'] === 'changed') aria-current="page" @endif>Changed since made {{ number_format($counts['changed']) }}</a>
    </nav>

    @if ($cards->isEmpty())
        <div class="card empty"><p class="muted">
            @if ($counts['waiting'] === 0 && ! $filtered)
                No card waits. Cards come from each family's facts after the cross-check, and from the drafted answers to the family questions.
            @else
                No card in this view.
            @endif
        </p></div>
    @else
        @if ($canAssign)
            <form method="post" action="{{ route('knowledge.queue.assign') }}" class="stack" id="assign-form">
                @csrf
                @foreach ($here as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <fieldset class="card stack-sm">
                    <legend class="label">Give cards to</legend>
                    <div class="filters">
                        <div class="field field-wide">
                            <label class="label" for="a-person">Person</label>
                            <select class="input" id="a-person" name="assignee" required aria-describedby="a-hint">
                                <option value="">Pick someone</option>
                                <option value="topic" @selected(old('assignee') === 'topic')>Back to the people who hold the topic</option>
                                @foreach ($reviewers as $id => $r)
                                    <option value="{{ $id }}" @selected(old('assignee') === (string) $id)>{{ $r['name'] }} ({{ $r['department'] ?? 'no department' }}{{ $r['own'] ? ', '.implode(' ', $r['own']) : '' }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="field field-wide">
                            <label class="label" for="a-note">Note for them <span class="muted">(optional)</span></label>
                            <input class="input" id="a-note" name="note" maxlength="{{ \App\Knowledge\Queue::NOTE_MAX }}" value="{{ old('note') }}" autocomplete="off">
                        </div>
                    </div>
                    <p class="row-meta" id="a-hint">A card given to a person reaches only them, whatever its topic, until it is given back. If they can no longer review cards, it goes back to the topic's people by itself.</p>
                    <div class="cluster">
                        <button type="submit" name="scope" value="ticked" class="btn btn-secondary"><x-icon name="forward" />Give ticked</button>
                        <button type="submit" name="scope" value="all" class="btn btn-ghost"><x-icon name="forward" />Give all {{ number_format(min($counts[$filter['show']], \App\Knowledge\Queue::ASSIGN_MAX)) }} shown</button>
                    </div>
                </fieldset>
        @endif
        <ol class="fact-list" role="list" aria-label="Cards">
            @foreach ($cards as $card)
                @php
                    $fact = $card->fact_id ? ($facts[$card->fact_id] ?? null) : null;
                    $p = $card->site_id ? ($products[$card->site_id] ?? null) : null;
                    $route = $routing['topics'][$card->topic] ?? null;
                    $held = $card->assignee_id && in_array((int) $card->assignee_id, $holders, true);
                    $title = $card->isText() ? $card->statement : ($fact ? $fact->attribute.': '.$fact->current() : 'This fact is gone; the card leaves on the next build.');
                    $open = $card->fact_id ? route('knowledge.facts.show', $card->fact_id) : route('knowledge.families.cards', [$card->catalog_family_id, 'topic' => $card->topic, 'kind' => $card->kind]);
                @endphp
                <li class="card stack-sm">
                    <div class="card-head">
                        <div class="cluster">
                            @if ($canAssign)
                                <input class="pick" type="checkbox" name="ids[]" value="{{ $card->id }}" id="pick-{{ $card->id }}" aria-describedby="card-{{ $card->id }}">
                                <label class="visually-hidden" for="pick-{{ $card->id }}">Tick card {{ $card->id }}</label>
                            @endif
                            <div class="stack-sm" id="card-{{ $card->id }}">
                                @if ($card->isText() && $card->question)
                                    <span class="row-meta">{{ \App\Knowledge\Questions::text((string) $card->question) }}</span>
                                @endif
                                <a class="row-title" href="{{ $open }}">{{ $title }}</a>
                                <span class="row-meta">
                                    {{ $familyNames[$card->catalog_family_id] ?? 'Family #'.$card->catalog_family_id }}
                                    @if ($card->site_id)
                                        · {{ $p?->title ?: '#'.$card->site_id }}{{ $p?->sku ? ' ('.$p->sku.')' : '' }}
                                    @endif
                                    · waiting since <time datetime="{{ $card->opened_at?->toIso8601String() }}">{{ $card->opened_at?->format('j M Y') }}</time>
                                </span>
                            </div>
                        </div>
                        <div class="cluster">
                            <span class="chip {{ $card->kind === 'conflict' ? 'chip-danger' : '' }}">{{ \App\Models\Card::KINDS[$card->kind] ?? $card->kind }}</span>
                            <span class="chip" title="{{ $topics[$card->topic] ?? '' }}">{{ $card->topic }}</span>
                            @if ($card->status === 'changed')
                                <span class="chip chip-warning">{{ \App\Models\Card::STATUSES['changed'] }}</span>
                            @endif
                        </div>
                    </div>
                    <p class="row-meta">
                        @if ($held)
                            <strong>Given to {{ $reviewers[$card->assignee_id]['name'] }}</strong>@if ($card->assigned_by) by {{ $names[$card->assigned_by] ?? 'someone who left' }}@endif{{ $card->assigned_at ? ' on '.$card->assigned_at->format('j M Y') : '' }}.
                            @if ($card->assign_note)
                                <q>{{ $card->assign_note }}</q>
                            @endif
                        @else
                            @if ($card->assignee_id)
                                Was given to {{ $names[$card->assignee_id] ?? 'someone who left' }}, who can no longer review cards: back with the topic's people.
                            @endif
                            @if ($route && $route['nobody'])
                                Waits: nobody can review cards yet.
                            @elseif ($route && $route['outside'])
                                <strong>Outside department:</strong> nobody holds {{ $card->topic }}, so every reviewer gets it.
                            @elseif ($route)
                                Reaches {{ $route['departments'] ? implode(', ', $route['departments']) : 'the people who hold '.$card->topic }} ({{ $route['people'] }} {{ $route['people'] === 1 ? 'person' : 'people' }}).
                            @endif
                        @endif
                        @if ($card->note)
                            {{ $card->note }}
                        @endif
                    </p>
                </li>
            @endforeach
        </ol>
        @if ($canAssign)
            </form>
        @endif
        @include('pagination', ['paginator' => $cards])
    @endif
</section>
@endsection
