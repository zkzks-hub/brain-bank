{{-- Platform: the AI ledger. Every request sent to a provider, newest first, with filters. Super Admin only. --}}
@extends('shell')

@section('title', 'Calls')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Calls</h1>
        <p class="muted measure">Every request sent to a provider: retries, repair requests and fallbacks each have their own line. Cost comes from the model's prices at the time of the call. Totals by day, task and provider are on Usage and cost.</p>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'calls'])

<form class="card filters" method="get" action="{{ route('platform.ai.calls') }}" aria-label="Filter the calls">
    <div class="field">
        <label class="label" for="f-task">Task</label>
        <select class="input" id="f-task" name="task">
            <option value="">All</option>
            @foreach (\App\Ai\Tasks::ALL as $name => $task)
                <option value="{{ $name }}" @selected($filter['task'] === $name)>{{ $task['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label class="label" for="f-company">Company</label>
        <select class="input" id="f-company" name="company">
            <option value="">All</option>
            <option value="platform" @selected($filter['company'] === 'platform')>Platform only</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected($filter['company'] === $company->id)>{{ $company->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label class="label" for="f-outcome">Outcome</label>
        <select class="input" id="f-outcome" name="outcome">
            <option value="">All</option>
            @foreach (\App\Models\AiCall::OUTCOMES as $value => $label)
                <option value="{{ $value }}" @selected($filter['outcome'] === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="form-actions">
        <button type="submit" class="btn btn-secondary">Show</button>
    </div>
</form>

<div class="stat-grid" role="group" aria-label="Totals for these calls">
    <div class="card stat"><span class="stat-note">Calls</span><span class="stat-value">{{ number_format($totals->calls) }}</span></div>
    <div class="card stat"><span class="stat-note">Tokens in · out</span><span class="stat-value">{{ number_format($totals->input_tokens) }} · {{ number_format($totals->output_tokens) }}</span></div>
    <div class="card stat"><span class="stat-note">Cost</span><span class="stat-value">${{ number_format((float) $totals->cost, 4) }}</span></div>
</div>

@if ($calls->isEmpty())
    <section class="card empty stack">
        <h2>No calls</h2>
        <p class="muted">Calls appear here as soon as a task runs. Try one from its routing page.</p>
    </section>
@else
    @include('platform.ai._calls-table', ['calls' => $calls, 'showTask' => true])
    {{ $calls->links('pagination') }}
@endif
@endsection
