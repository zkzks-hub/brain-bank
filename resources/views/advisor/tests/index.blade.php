{{--
    The advisor's test set (S11 part 3, plan A15 and 8.6; docs/ADVISOR.md "Test set and gates"): the setup visitors
    get and whether it passed its gates, the set against its minimums, a run on any model (CEOs and the Super
    Admin), the latest run of each setup side by side, and the runs.
--}}
@extends('shell')

@section('title', 'Test set · Website advisor')

@section('content')
@php
    $effortLabel = fn (string $step) => \App\Ai\Providers::EFFORT[$step] ?? ucfirst($step);
    $short = \App\Advisor\TestSet::shortOf($counts);
    $chosen = (int) old('model', ($live['models']['main'] ?? null)?->id);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Advisor test set</h1>
        <p class="muted measure">Before visitors get an answer from a model, the model answers every question of {{ $company->name }}'s test set, exactly as a visitor's first question would be answered. Four gates score it in code. The advisor is switched on, and its model changed, only on a setup whose latest run passed all four.</p>
    </div>
</div>

@include('advisor._subnav', ['here' => 'tests'])

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif

<section class="card stack" aria-labelledby="live">
    <div class="card-head">
        <h2 id="live">What visitors get</h2>
        @if ($ready['ok'])
            <span class="chip chip-success"><x-icon name="check-circle" />Passed its gates</span>
        @else
            <span class="chip chip-warning"><x-icon name="alert-triangle" />No passing run</span>
        @endif
    </div>
    @if (! isset($live['models']['main']))
        <p class="muted measure">No model answers on the website yet. The Super Admin routes "Answer on the website" under AI &gt; Task routing; until then the advisor offers your team for every question.</p>
    @else
        <dl class="details">
            @foreach ($live['models'] as $slot => $model)
                <div>
                    <dt>{{ $slot === 'main' ? 'Main model' : 'Fallback' }}</dt>
                    <dd>{{ $model->provider->name }} · {{ $model->label }} · {{ $effortLabel($live['effort']) }}
                        @if (isset($ready['runs'][$slot])) · <a href="{{ route('advisor.tests.run', $ready['runs'][$slot]->id) }}">run #{{ $ready['runs'][$slot]->id }} passed</a>@endif
                    </dd>
                </div>
            @endforeach
        </dl>
        <p class="hint measure">Prompt {{ $version }}. A run counts for {{ \App\Advisor\Gates::VALID_DAYS }} days, on the same model id, effort and prompt.</p>
    @endif
    @if (! $ready['ok'] && isset($live['models']['main']))
        <ul class="answer-list" role="list" aria-label="Why the setup cannot be switched on">
            @foreach ($ready['problems'] as $problem)
                <li>{{ $problem }}</li>
            @endforeach
        </ul>
    @endif
    @if ($enabled && ! $ready['ok'])
        <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>The advisor is on, but the setup visitors get has no passing run now. It stays on; run the test set on it to check it again.</span></p>
    @elseif ($enabled === false && $ready['ok'] && $canRun)
        <p class="alert alert-info"><x-icon name="info" /><span>The setup passed. You can switch the advisor on in <a href="{{ route('advisor.settings') }}">Settings</a>.</span></p>
    @endif
</section>

<section class="stack" aria-labelledby="set">
    <div class="card-head">
        <h2 id="set">The questions</h2>
        <a class="btn btn-sm btn-secondary" href="{{ route('advisor.tests.questions') }}"><x-icon name="arrow-right" />All questions</a>
    </div>
    <div class="tiles tiles-3">
        @foreach (\App\Advisor\TestSet::KINDS as $kind => [$label, $min, $about])
            <a class="tile" href="{{ route('advisor.tests.questions', ['kind' => $kind]) }}">
                <span class="tile-label">{{ $label }}</span>
                <span class="stat-value">{{ number_format($counts[$kind]) }}</span>
                <span class="row-meta">at least {{ $min }} to pass @if ($counts[$kind] >= $min)<span class="visually-hidden">: enough</span><x-icon name="check" />@endif</span>
            </a>
        @endforeach
    </div>
    @if ($short !== [])
        <p class="hint measure">Before a run can pass, the set needs more {{ implode('; ', $short) }}.</p>
    @endif
</section>

@if ($canRun)
    <section class="card stack" aria-labelledby="start">
        <h2 id="start">Run the test set</h2>
        @if ($busy)
            <p class="alert alert-info" role="status"><x-icon name="clock" /><span>Run #{{ $busy->id }} on {{ $busy->setup() }} is going: {{ number_format($busy->answered) }} of {{ number_format($busy->cases) }} answered. <a href="{{ route('advisor.tests.run', $busy->id) }}">Follow it</a>.</span></p>
        @elseif ($models->isEmpty())
            <p class="muted">No model is in use yet. The Super Admin adds a provider and its models under AI.</p>
        @else
            <form class="stack" method="post" action="{{ route('advisor.tests.start') }}" novalidate>
                @csrf
                @if ($errors->has('model'))
                    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('model') }}</span></p>
                @endif
                <div class="form-row">
                    <div class="field">
                        <label class="label" for="f-model">Model</label>
                        <select class="input" id="f-model" name="model" aria-describedby="f-model-hint">
                            @foreach ($models as $provider => $list)
                                <optgroup label="{{ $provider }}">
                                    @foreach ($list as $model)
                                        <option value="{{ $model->id }}" @selected($chosen === $model->id)>{{ $model->label }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                        <p class="hint" id="f-model-hint">Any model in use, to compare it before a switch. The advisor reads public information only, so any provider may answer.</p>
                    </div>
                    <div class="field">
                        <label class="label" for="f-effort">Effort</label>
                        <select class="input" id="f-effort" name="effort">
                            @foreach (\App\Ai\Providers::EFFORT as $step => $label)
                                <option value="{{ $step }}" @selected(old('effort', $live['effort']) === $step)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <p class="hint measure">{{ number_format(array_sum($counts)) }} questions, answered one after another in the background (a few minutes). Each answer is an AI call on {{ $company->name }}'s ledger; the monthly AI caps apply. At most {{ \App\Advisor\TestRuns::DAY_MAX }} runs a day.</p>
                <div class="form-actions"><button type="submit" class="btn btn-primary" @disabled(array_sum($counts) === 0)><x-icon name="bolt" />Start the run</button></div>
            </form>
        @endif
    </section>
@endif

<section class="stack" aria-labelledby="compare">
    <h2 id="compare">Latest run of each setup</h2>
    @if ($latest->isEmpty())
        <div class="card empty"><p class="muted">No finished run on prompt {{ $version }} yet.</p></div>
    @else
        <div class="table-wrap" tabindex="0" role="region" aria-label="Table of the latest run of each setup">
            <table class="table gate-table">
                <caption class="visually-hidden">The latest finished run of each model and effort, with its gates</caption>
                <thead>
                    <tr>
                        <th scope="col">Setup</th>
                        @foreach (\App\Advisor\Gates::GATES as $key => [$title, $about, $percent])
                            <th scope="col">{{ $title }} <span class="row-meta">{{ $percent }}%</span></th>
                        @endforeach
                        <th scope="col" class="num">Buyer questions answered</th>
                        <th scope="col" class="num">Seconds, average · slowest</th>
                        @if ($showCost)<th scope="col" class="num">Usage $</th>@endif
                        <th scope="col">Result</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($latest as $r)
                        <tr>
                            <th scope="row">
                                <a href="{{ route('advisor.tests.run', $r->id) }}">{{ $r->label }}</a>
                                <span class="row-meta">{{ $r->provider }} · {{ $effortLabel($r->effort) }} · <time datetime="{{ $r->created_at->toIso8601String() }}">{{ $r->created_at->format('j M Y') }}</time></span>
                            </th>
                            @foreach (array_keys(\App\Advisor\Gates::GATES) as $key)
                                <td>@include('advisor.tests._gate', ['g' => $r->gates['gates'][$key]])</td>
                            @endforeach
                            <td class="num">{{ number_format($r->gates['answered'] ?? 0) }} of {{ number_format($r->gates['sets']['buyer'] ?? 0) }}</td>
                            <td class="num">{{ $r->seconds() !== null ? number_format($r->seconds(), 1) : '–' }} · {{ number_format($r->ms_max / 1000, 1) }}</td>
                            @if ($showCost)<td class="num">{{ number_format(\App\Billing\Pricing::price($company, (float) $r->cost), 4) }}</td>@endif
                            <td>@include('advisor.tests._verdict', ['run' => $r])</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>

<section class="stack" aria-labelledby="runs">
    <h2 id="runs">Runs</h2>
    @if ($runs->isEmpty())
        <div class="card empty"><p class="muted">No run yet.{{ $canRun ? ' Start one above.' : ' A CEO of '.$company->name.' starts them.' }}</p></div>
    @else
        <ul class="list card test-list" aria-label="Runs, newest first">
            @foreach ($runs as $r)
                <li class="row">
                    <div class="row-main">
                        <a class="row-title" href="{{ route('advisor.tests.run', $r->id) }}">Run #{{ $r->id }} · {{ $r->setup() }}</a>
                        <span class="row-meta">
                            <time datetime="{{ $r->created_at->toIso8601String() }}">{{ $r->created_at->format('j M Y, H:i') }}</time> UTC
                            · {{ $r->starter?->name ?? 'A former colleague' }} · {{ number_format($r->cases) }} questions · prompt {{ $r->prompt_version }}
                        </span>
                    </div>
                    @include('advisor.tests._verdict', ['run' => $r])
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
