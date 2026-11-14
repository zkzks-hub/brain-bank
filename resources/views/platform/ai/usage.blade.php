{{-- Platform: usage and cost. One month of the AI ledger by day, task, provider and company. Super Admin only. --}}
@extends('shell')

@section('title', 'Usage and cost')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Usage and cost</h1>
        <p class="muted measure">Calls, tokens and cost for one month, read from the calls list. Every request counts, retries and repair requests included. Months follow UTC.</p>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'usage'])

<form class="card filters" method="get" action="{{ route('platform.ai.usage') }}" aria-label="Choose the month and company">
    <div class="field">
        <label class="label" for="f-month">Month</label>
        <input class="input" type="month" id="f-month" name="month" value="{{ $month->format('Y-m') }}" max="{{ now()->format('Y-m') }}">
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
    <div class="form-actions">
        <button type="submit" class="btn btn-secondary">Show</button>
    </div>
</form>

<div class="cluster">
    <a class="btn btn-ghost btn-sm" href="{{ route('platform.ai.usage', array_filter(['month' => $previous->format('Y-m'), 'company' => $filter['company']])) }}"><x-icon name="arrow-left" />{{ $previous->format('F Y') }}</a>
    <strong>{{ $month->format('F Y') }}</strong>
    @if ($next)
        <a class="btn btn-ghost btn-sm" href="{{ route('platform.ai.usage', array_filter(['month' => $next->format('Y-m'), 'company' => $filter['company']])) }}">{{ $next->format('F Y') }}<x-icon name="arrow-right" /></a>
    @endif
</div>

<div class="stat-grid" role="group" aria-label="Totals for {{ $month->format('F Y') }}">
    <div class="card stat"><span class="stat-note">Calls</span><span class="stat-value">{{ number_format($totals->calls) }}</span></div>
    <div class="card stat"><span class="stat-note">Valid answers</span><span class="stat-value">{{ number_format((int) $totals->ok_calls) }}</span></div>
    <div class="card stat"><span class="stat-note">Tokens in · out</span><span class="stat-value">{{ number_format($totals->input_tokens) }} · {{ number_format($totals->output_tokens) }}</span></div>
    <div class="card stat"><span class="stat-note">Cost</span><span class="stat-value">${{ number_format((float) $totals->cost, 4) }}</span></div>
</div>

@if ((int) $totals->calls === 0)
    <section class="card empty stack">
        <h2>No calls in {{ $month->format('F Y') }}</h2>
        <p class="muted">Calls appear here as soon as a task runs. Try one from its routing page.</p>
    </section>
@else
    <section class="stack" aria-labelledby="by-day">
        <h2 id="by-day">By day</h2>
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">Usage by day</caption>
                <thead>
                    <tr>
                        <th scope="col">Day</th>
                        <th scope="col" class="num">Calls</th>
                        <th scope="col" class="num">Tokens in · out</th>
                        <th scope="col" class="num">Cost $</th>
                        <th scope="col" class="meter-cell"><span class="visually-hidden">Cost against the busiest day</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($days as $day)
                        @php($cost = (float) $day->cost)
                        <tr>
                            <th scope="row" class="nowrap"><time datetime="{{ $day->day }}">{{ \Illuminate\Support\Carbon::parse($day->day)->format('D j M') }}</time></th>
                            <td class="num">{{ number_format($day->calls) }}</td>
                            <td class="num nowrap">{{ number_format($day->input_tokens) }} · {{ number_format($day->output_tokens) }}</td>
                            <td class="num">{{ number_format($cost, 4) }}</td>
                            <td class="meter-cell">
                                <x-meter :parts="[['value' => $cost, 'label' => 'spent', 'class' => 'meter-a'], ['value' => max(0, $maxDay - $cost), 'label' => 'below the busiest day', 'class' => 'meter-c']]"
                                    :label="'$'.number_format($cost, 2).' of the busiest day\'s $'.number_format($maxDay, 2)" />
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <div class="usage-grid">
        <section class="stack" aria-labelledby="by-task">
            <h2 id="by-task">By task</h2>
            @include('platform.ai._usage-table', ['title' => 'Task', 'rows' => $byTask->each(fn ($row) => $row->name = \App\Ai\Tasks::ALL[$row->task]['label'] ?? $row->task)])
        </section>
        <section class="stack" aria-labelledby="by-provider">
            <h2 id="by-provider">By provider</h2>
            @include('platform.ai._usage-table', ['title' => 'Provider', 'rows' => $byProvider])
        </section>
        @if ($byCompany->isNotEmpty())
            <section class="stack" aria-labelledby="by-company">
                <h2 id="by-company">By company</h2>
                @include('platform.ai._usage-table', ['title' => 'Company', 'rows' => $byCompany])
            </section>
        @endif
    </div>
@endif
@endsection
