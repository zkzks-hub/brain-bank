{{--
    Points (S10 part 1, docs/REWARDS.md): my points and my ledger lines; for the company's CEOs and the
    Super Admin, every line (one person or all), taking a line back with a reason, and the point values.
--}}
@extends('shell')

@section('title', 'Points')

@section('content')
@php
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.(abs($n) === 1 ? $one : $many);
    $query = array_filter(['person' => $manages ? $person?->id : null]);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $manages ? 'Points' : 'My points' }}</h1>
        <p class="muted measure">Points follow checked results, not clicks: answers to questions, corrections that become the value, settled conflicts, statements found true, and test questions that found a gap. Every point is a line below, tied to what earned it. Points come back off when a decision is undone or a fact is later found wrong. Badges mark milestones, counted from results that still stand.</p>
    </div>
</div>

@if ($manages)
    <form class="card filters" method="get" action="{{ route('points') }}" aria-label="Choose whose points">
        <div class="field field-wide">
            <label class="label" for="p-person">Person</label>
            <select class="input" id="p-person" name="person">
                <option value="">Everyone in {{ $company->name }}</option>
                @foreach ($people as $option)
                    <option value="{{ $option->id }}" @selected($person?->id === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-secondary">Show</button></div>
    </form>
@endif

@if ($totals !== null)
    <div class="stat-grid" role="group" aria-label="{{ $own ? 'My points' : 'Points of '.$person->name }}">
        <div class="card stat">
            <span class="stat-note">This month</span>
            <span class="stat-value">{{ number_format($totals['month']) }}</span>
            <span class="stat-note">{{ $own ? 'in your time zone' : 'in their time zone' }}</span>
        </div>
        <div class="card stat">
            <span class="stat-note">In all</span>
            <span class="stat-value">{{ number_format($totals['total']) }}</span>
            <span class="stat-note">in {{ $company->name }}</span>
        </div>
    </div>
@endif

@if ($badges !== null)
    <section class="card stack" aria-labelledby="badges" id="badges-section">
        <div class="stack-xs">
            <h2 id="badges">{{ $own ? 'My badges' : 'Badges of '.$person->name }}</h2>
            <p class="muted measure">Earned once and kept. Undone decisions, facts found wrong later and points taken back do not count towards one.</p>
        </div>
        @include('points._badges', ['badges' => $badges, 'own' => $own])
    </section>
@endif

@if ($team !== null)
    @php
        $badgeNames = fn (array $keys) => \App\Rewards\Badges::names($keys, $thresholds)->implode(', ');
    @endphp
    <section class="card stack" aria-labelledby="team">
        <div class="stack-xs">
            <h2 id="team">Points by department</h2>
            <p class="muted measure">Departments are the comparison everyone in {{ $company->name }} sees. This month starts on the 1st in your time zone.</p>
        </div>
        @if ($team['departments']->isEmpty())
            <p class="muted">Nobody in {{ $company->name }} yet.</p>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-label="Table of points by department">
                <table class="table">
                    <caption class="visually-hidden">Points by department, most points this month first</caption>
                    <thead>
                        <tr><th scope="col">Department</th><th scope="col" class="num">People</th><th scope="col" class="num">This month</th><th scope="col" class="num">In all</th><th scope="col" class="num">Badges</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($team['departments'] as $row)
                            <tr><th scope="row">{{ $row['name'] }}</th><td class="num">{{ number_format($row['people']) }}</td><td class="num">{{ number_format($row['month']) }}</td><td class="num">{{ number_format($row['total']) }}</td><td class="num">{{ number_format($row['badges']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @if ($manages && $team['people']->isNotEmpty())
            <h3 id="by-person">By person</h3>
            <p class="muted measure">Only CEOs and the Super Admin see this table. It is in order of department and name, not a ranking.</p>
            <div class="table-wrap" tabindex="0" role="region" aria-labelledby="by-person">
                <table class="table">
                    <caption class="visually-hidden">Points and badges by person, in order of department and name</caption>
                    <thead>
                        <tr><th scope="col">Person</th><th scope="col">Department</th><th scope="col" class="num">This month</th><th scope="col" class="num">In all</th><th scope="col">Badges</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($team['people'] as $row)
                            <tr>
                                <th scope="row"><a href="{{ route('points', ['person' => $row['user']]) }}">{{ $row['name'] }}</a>@unless ($row['active']) <span class="row-meta">(no longer active)</span>@endunless</th>
                                <td>{{ $row['department'] }}</td>
                                <td class="num">{{ number_format($row['month']) }}</td>
                                <td class="num">{{ number_format($row['total']) }}</td>
                                <td>{{ $row['badges'] === [] ? 'None yet' : $badgeNames($row['badges']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($ranked !== null)
        <section class="card stack" aria-labelledby="ranking">
            <div class="stack-xs">
                <h2 id="ranking">Ranking this month</h2>
                <p class="muted measure">A CEO switched this on, so everyone in {{ $company->name }} sees it. Only people with points this month are listed.</p>
            </div>
            @if ($ranked->isEmpty())
                <p class="muted">Nobody has points this month yet.</p>
            @else
                <ol class="list ranking-list">
                    @foreach ($ranked as $row)
                        <li class="row">
                            <span class="row-main">
                                <span class="row-title"><span class="ranking-place">{{ $row['place'] }}.</span> {{ $row['name'] }}</span>
                                <span class="row-meta">{{ $row['department'] }}</span>
                            </span>
                            <span class="row-num">{{ $plural($row['month'], 'point', 'points') }}</span>
                        </li>
                    @endforeach
                </ol>
            @endif
        </section>
    @endif
@endif

<section class="card stack" aria-labelledby="lines">
    <h2 id="lines">{{ $person ? ($own ? 'My lines' : 'Lines of '.$person->name) : 'Every line' }}</h2>
    @error('reason')
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
    @enderror
    @if ($lines->isEmpty())
        <p class="muted">{{ $before ? 'No older lines.' : ($person && $own ? 'No points yet. They come with your first checked result.' : 'No points yet.') }}</p>
    @else
        <ul class="list">
            @foreach ($lines as $line)
                @php
                    $rule = \App\Rewards\Points::RULES[$line->rule][0] ?? $line->rule;
                    $taken = $line->reversal;
                @endphp
                <li class="stack-sm" id="line-{{ $line->id }}">
                    <div class="row">
                    <span class="row-main">
                        <span class="row-title">
                            @if ($line->isReversal())
                                {{ $line->points > 0 ? 'Given back' : 'Taken back' }}: {{ $rule }}
                            @else
                                {{ $rule }}
                            @endif
                        </span>
                        <span class="row-meta">
                            @if (! $person){{ $line->user?->name ?? 'Removed account' }} · @endif
                            <time datetime="{{ $line->created_at->toIso8601String() }}">{{ $line->created_at->format('j M Y, H:i') }} UTC</time>
                            @if ($line->for) · {{ \Illuminate\Support\Str::limit($line->for, 120) }}@endif
                            @if ($line->isReversal()) · {{ \App\Rewards\Points::REASONS[$line->reason] ?? $line->reason }}@endif
                            @if ($taken) · Taken back {{ $taken->created_at->format('j M Y') }}: {{ mb_strtolower(\App\Rewards\Points::REASONS[$taken->reason] ?? $taken->reason) }}@endif
                        </span>
                    </span>
                    <span class="chip {{ $line->points > 0 ? ($taken ? '' : 'chip-success') : 'chip-warning' }}">
                        {{ $line->points > 0 ? '+' : '' }}{{ $plural($line->points, 'point', 'points') }}
                    </span>
                    </div>
                    @if ($manages && ! $line->isReversal() && ! $taken && $line->points > 0)
                        <details class="disclosure">
                            <summary>Take back</summary>
                            <form class="inline-form" method="post" action="{{ route('points.take-back', $line->id) }}">
                                @csrf
                                <div class="field field-wide">
                                    <label class="label" for="why-{{ $line->id }}">Why (the person sees it in the log)</label>
                                    <input class="input" type="text" id="why-{{ $line->id }}" name="reason" maxlength="{{ \App\Rewards\Points::REASON_MAX }}" required>
                                </div>
                                <button type="submit" class="btn btn-ghost"><x-icon name="undo" />Take back {{ $plural($line->points, 'point', 'points') }}</button>
                            </form>
                        </details>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
    @if ($before || $more)
        <nav class="pager" aria-label="Pages">
            @if ($before)
                <a class="btn btn-ghost" href="{{ route('points', $query) }}"><x-icon name="arrow-left" />Newest</a>
            @else
                <span></span>
            @endif
            @if ($more)
                <a class="btn btn-ghost" href="{{ route('points', $query + ['before' => $more]) }}">Older<x-icon name="arrow-right" /></a>
            @endif
        </nav>
    @endif
</section>

@if ($manages)
    <section class="card stack" aria-labelledby="values" id="values-section">
        <div class="stack-xs">
            <h2 id="values">Point values</h2>
            <p class="muted measure">What each checked result earns in {{ $company->name }}. A new value counts from the moment it is saved; points already earned stay as they are. 0 turns a rule off. Skips and forwards never earn points, and nothing rewards streaks or daily presence.</p>
        </div>
        <form class="stack" method="post" action="{{ route('points.values') }}" novalidate>
            @csrf
            @method('put')
            @if ($errors->hasAny(array_keys(\App\Rewards\Points::RULES + \App\Rewards\Points::LIMITS)))
                <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the values marked below.</span></p>
            @endif
            <div class="table-wrap">
                <table class="table">
                    <caption class="visually-hidden">Point values</caption>
                    <thead>
                        <tr><th scope="col">Result</th><th scope="col">Points</th></tr>
                    </thead>
                    <tbody>
                        @foreach (\App\Rewards\Points::RULES + \App\Rewards\Points::LIMITS as $key => $rule)
                            @php
                                $id = 'v-'.$key;
                                $error = $errors->first($key);
                                $max = \App\Rewards\Points::LIMITS[$key][2] ?? \App\Rewards\Points::RULE_MAX;
                            @endphp
                            <tr>
                                <th scope="row">
                                    <span class="row-main">
                                        <label for="{{ $id }}">{{ $rule[0] }}</label>
                                        <span class="row-meta" id="{{ $id }}-about">{{ isset(\App\Rewards\Points::LIMITS[$key]) ? $rule[3] : $rule[2] }} Default {{ $rule[1] }}.</span>
                                    </span>
                                </th>
                                <td>
                                    <input class="input cap-input" type="number" inputmode="numeric" step="1" min="0" max="{{ $max }}"
                                        id="{{ $id }}" name="{{ $key }}" value="{{ old($key, $values[$key]) }}"
                                        aria-describedby="{{ $id }}-about{{ $error ? ' '.$id.'-error' : '' }}" @if ($error) aria-invalid="true" @endif>
                                    @if ($error)
                                        <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><x-icon name="check" />Save values</button></div>
        </form>
    </section>
@endif
@if ($manages)
    <section class="card stack" aria-labelledby="badge-settings" id="badge-settings-section">
        <div class="stack-xs">
            <h2 id="badge-settings">Badges and ranking</h2>
            <p class="muted measure">How many results each badge needs in {{ $company->name }}. A new threshold counts from the next result; badges already earned stay. First session needs no number.</p>
        </div>
        <form class="stack" method="post" action="{{ route('points.badges') }}" novalidate>
            @csrf
            @method('put')
            @if ($errors->hasAny(array_keys(\App\Rewards\Badges::BADGES)))
                <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the numbers marked below.</span></p>
            @endif
            <div class="table-wrap">
                <table class="table">
                    <caption class="visually-hidden">Badge thresholds</caption>
                    <thead>
                        <tr><th scope="col">Badge</th><th scope="col">Results needed</th></tr>
                    </thead>
                    <tbody>
                        @foreach (\App\Rewards\Badges::BADGES as $key => $badge)
                            @continue($badge[2] === null)
                            @php
                                $id = 'b-'.$key;
                                $error = $errors->first($key);
                            @endphp
                            <tr>
                                <th scope="row">
                                    <span class="row-main">
                                        <label for="{{ $id }}">{{ \App\Rewards\Badges::name($key, $thresholds) }}</label>
                                        <span class="row-meta" id="{{ $id }}-about">{{ \App\Rewards\Badges::about($key, $thresholds) }} Default {{ $badge[2] }}.</span>
                                    </span>
                                </th>
                                <td>
                                    <input class="input cap-input" type="number" inputmode="numeric" step="1" min="1" max="{{ \App\Rewards\Badges::THRESHOLD_MAX }}"
                                        id="{{ $id }}" name="{{ $key }}" value="{{ old($key, $thresholds[$key]) }}"
                                        aria-describedby="{{ $id }}-about{{ $error ? ' '.$id.'-error' : '' }}" @if ($error) aria-invalid="true" @endif>
                                    @if ($error)
                                        <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <fieldset class="choice-list" aria-describedby="ranking-hint">
                <legend class="label">Ranking of people</legend>
                <p class="hint" id="ranking-hint">Off by default. When on, everyone in {{ $company->name }} sees a list of people by points this month, on their Points page. Rankings in public can push volume over care, so departments stay the main comparison.</p>
                <label class="choice choice-compact">
                    <input type="checkbox" name="{{ \App\Rewards\Badges::RANKING }}" value="1" @checked(old(\App\Rewards\Badges::RANKING, $ranking))>
                    <span>Show everyone the ranking of people</span>
                </label>
            </fieldset>
            <div class="form-actions"><button type="submit" class="btn btn-primary"><x-icon name="check" />Save badges and ranking</button></div>
        </form>
    </section>
@endif
@endsection
