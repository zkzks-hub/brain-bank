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
        <p class="muted measure">Points follow checked results, not clicks: answers to questions, corrections that become the value, settled conflicts, statements found true, and test questions that found a gap. Every point is a line below, tied to what earned it. Points come back off when a decision is undone or a fact is later found wrong.</p>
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
@endsection
