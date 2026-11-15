{{-- Platform: one AI task. Its routing (main, fallback, effort, output limit), a try on its sample input, and its latest calls. --}}
@extends('shell')

@section('title', $task['label'])

@section('content')
@php
    $internal = $task['data'] === 'internal';
    $options = function (?int $selected, bool $blank) use ($models, $internal) {
        return view('platform.ai._model-options', compact('models', 'selected', 'blank', 'internal'))->render();
    };
@endphp
<a class="back-link" href="{{ route('platform.ai.tasks') }}"><x-icon name="arrow-left" />Task routing</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $task['label'] }}</h1>
        <p class="muted measure">{{ $task['about'] }}</p>
        <div class="cluster">
            @if ($internal)
                <span class="chip chip-brass"><x-icon name="shield" />Internal knowledge</span>
            @else
                <span class="chip">Public material</span>
            @endif
            <span class="muted">Prompt {{ $task['version'] }}</span>
            <span class="muted">
                @if ($cap['state'] === 'none')
                    No monthly cap · ${{ number_format($cap['spent'], 2) }} this month
                @else
                    ${{ number_format($cap['spent'], 2) }} of its ${{ number_format($cap['limit'], 2) }} monthly cap ({{ $cap['percent'] }} %)
                @endif
                · <a href="{{ route('platform.ai.caps') }}">Caps</a>
            </span>
        </div>
    </div>
</div>

@if ($internal)
    <p class="alert alert-info"><x-icon name="info" /><span>This task reads internal facts or staff input. It only runs on a provider that may receive internal knowledge and, for a company's work, that the company allowed on its page.</span></p>
@endif

<div class="person-grid">
    <form class="card form-card stack" method="post" action="{{ route('platform.ai.tasks.update', $task['name']) }}" novalidate aria-labelledby="routing">
        @csrf
        @method('put')
        <h2 id="routing">Routing</h2>
        @if ($errors->any())
            <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
        @endif
        @if ($models->isEmpty())
            <p class="muted">No models are in use yet. Add a provider and its models first.</p>
        @endif
        @foreach (['ai_model_id' => ['Main model', 'Every request goes here first.'], 'fallback_model_id' => ['Fallback', 'Used when the main model fails, refuses or cannot give valid data. Best on another provider.']] as $field => [$label, $hint])
            @php($error = $errors->first($field))
            <div class="field">
                <label class="label" for="f-{{ $field }}">{{ $label }} <span class="muted">(optional)</span></label>
                <select class="input" id="f-{{ $field }}" name="{{ $field }}" aria-describedby="f-{{ $field }}-hint{{ $error ? ' f-'.$field.'-error' : '' }}" @if ($error) aria-invalid="true" @endif>
                    {!! $options((int) old($field, $route->{$field}) ?: null, true) !!}
                </select>
                <p class="hint" id="f-{{ $field }}-hint">{{ $hint }}</p>
                @if ($error)
                    <p class="field-error" id="f-{{ $field }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                @endif
            </div>
        @endforeach
        <div class="form-row">
            <div class="field">
                <label class="label" for="f-effort">Effort</label>
                <select class="input" id="f-effort" name="effort" aria-describedby="f-effort-hint">
                    @foreach (\App\Ai\Providers::EFFORT as $step => $label)
                        <option value="{{ $step }}" @selected(old('effort', $route->effort ?? $task['effort']) === $step)>{{ $label }}</option>
                    @endforeach
                </select>
                <p class="hint" id="f-effort-hint">Each model turns this into its own setting.</p>
            </div>
            <x-field name="max_output_tokens" label="Output limit (tokens)" type="number" :value="$route->max_output_tokens" min="1" max="1000000"
                :hint="'Empty uses the task\'s '.number_format($task['max_output_tokens']).'. Never more than the model\'s own limit.'" />
        </div>
        @if ($testRuns !== null)
            <div class="field">
                <label class="label" for="f-override-reason">Reason to save without a passing test run <span class="muted">(optional)</span></label>
                <textarea class="input" id="f-override-reason" name="override_reason" rows="2" maxlength="500" aria-describedby="f-override-reason-hint{{ $errors->has('override_reason') ? ' f-override-reason-error' : '' }}" @error('override_reason') aria-invalid="true" @enderror>{{ old('override_reason') }}</textarea>
                <p class="hint" id="f-override-reason-hint">A new model, fallback or effort is saved only when every company whose advisor is on has a passing test run on it (run in the company's Advisor &gt; Test set). Leave this empty unless you mean to override that; at least {{ \App\Advisor\Gates::OVERRIDE_MIN }} characters, kept in the activity log.</p>
                @error('override_reason')
                    <p class="field-error" id="f-override-reason-error"><x-icon name="alert-circle" />{{ $message }}</p>
                @enderror
            </div>
        @endif
        <div class="form-actions">
            <button type="submit" class="btn">Save routing</button>
        </div>
    </form>

    <section class="card stack" aria-labelledby="try">
        <h2 id="try">Try it</h2>
        <p class="muted">Sends the task's sample input to one model through the whole check: schema, one repair request, retries. It spends tokens and is recorded in the calls. It stops after {{ \App\Ai\TryGuard::seconds() }} seconds, so pick a fast model or a low effort for a long task. No company data is sent.</p>
        <form class="stack" method="post" action="{{ route('platform.ai.tasks.try', $task['name']) }}">
            @csrf
            <div class="field">
                <label class="label" for="f-model">Model</label>
                <select class="input" id="f-model" name="model" required @error('model') aria-invalid="true" aria-describedby="f-model-error" @enderror>
                    {!! $options((int) old('model', $route->ai_model_id) ?: null, false) !!}
                </select>
                @error('model')
                    <p class="field-error" id="f-model-error"><x-icon name="alert-circle" />{{ $message }}</p>
                @enderror
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-secondary" @disabled($models->isEmpty())><x-icon name="arrow-right" />Try on the sample</button>
            </div>
        </form>
        <details class="disclosure">
            <summary>Sample input</summary>
            <pre class="code-block">{{ json_encode($sampleInput, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
        </details>
    </section>
</div>

@if ($tried)
    <section class="card stack" aria-labelledby="result">
        <div class="card-head">
            <h2 id="result">Result from {{ $tried['model'] }}</h2>
            <span class="cluster">
                @include('platform.ai._outcome', ['outcome' => $tried['ok'] ? 'ok' : ($tryCalls->last()?->outcome ?? 'error')])
                <span class="muted">{{ number_format($tryCalls->sum('input_tokens')) }} in · {{ number_format($tryCalls->sum('output_tokens')) }} out · ${{ number_format((float) $tryCalls->sum('cost'), 4) }} · {{ number_format($tryCalls->sum('milliseconds') / 1000, 1) }} s</span>
            </span>
        </div>
        @if ($tried['ok'])
            <pre class="code-block">{{ json_encode($tried['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
        @else
            <p>{{ $tried['error'] }}</p>
        @endif
        @if ($tryCalls->count() > 1)
            <p class="hint">This took {{ $tryCalls->count() }} requests. Each one is listed below.</p>
        @endif
    </section>
@endif

@if ($testRuns !== null)
    <section class="stack" aria-labelledby="test-runs">
        <h2 id="test-runs">Test runs of the website advisor</h2>
        <p class="muted measure">The latest finished run of each company, model and effort on prompt {{ $task['version'] }}. A switch of model, fallback or effort needs a passing run (at most {{ \App\Advisor\Gates::VALID_DAYS }} days old) for every company whose advisor is on. Runs are started in each company's Advisor &gt; Test set.</p>
        @if ($testRuns->isEmpty())
            <p class="muted">No finished run yet.</p>
        @else
            <div class="table-wrap" tabindex="0" role="region" aria-label="Table of advisor test runs">
                <table class="table gate-table">
                    <caption class="visually-hidden">Advisor test runs with their gates</caption>
                    <thead>
                        <tr>
                            <th scope="col">Company and setup</th>
                            @foreach (\App\Advisor\Gates::GATES as $key => [$title, $about, $percent])
                                <th scope="col">{{ $title }} <span class="row-meta">{{ $percent }}%</span></th>
                            @endforeach
                            <th scope="col" class="num">Seconds, average</th>
                            <th scope="col" class="num">Cost $</th>
                            <th scope="col">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($testRuns as $r)
                            <tr>
                                <th scope="row">{{ $r->tenant?->name ?? 'A removed company' }}
                                    <span class="row-meta">Run #{{ $r->id }} · {{ $r->setup() }} · <time datetime="{{ $r->created_at->toIso8601String() }}">{{ $r->created_at->format('j M Y') }}</time></span>
                                </th>
                                @foreach (array_keys(\App\Advisor\Gates::GATES) as $key)
                                    <td>@include('advisor.tests._gate', ['g' => $r->gates['gates'][$key]])</td>
                                @endforeach
                                <td class="num">{{ $r->seconds() !== null ? number_format($r->seconds(), 1) : '–' }}</td>
                                <td class="num">{{ number_format($r->cost, 4) }}</td>
                                <td>@include('advisor.tests._verdict', ['run' => $r])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endif

<section class="stack" aria-labelledby="calls">
    <div class="card-head">
        <h2 id="calls">Latest calls</h2>
        <a class="btn btn-sm btn-ghost" href="{{ route('platform.ai.calls', ['task' => $task['name']]) }}"><x-icon name="arrow-right" />All calls for this task</a>
    </div>
    @if ($calls->isEmpty())
        <p class="muted">No calls yet.</p>
    @else
        @include('platform.ai._calls-table', ['calls' => $calls])
    @endif
</section>
@endsection
