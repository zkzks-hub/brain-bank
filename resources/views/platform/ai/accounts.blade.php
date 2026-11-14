{{-- Platform: model, effort and budget per account (plan 8.7) for one company: what happens when a budget is used,
     department defaults, and each person's settings with this month's spend. Super Admin only. --}}
@extends('shell')

@section('title', 'AI per account')

@section('content')
@php
    $steps = \App\Ai\Providers::EFFORT;
    $modelName = fn ($model) => $model ? $model->label : 'Task routing';
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>AI per account</h1>
        <p class="muted measure">For the AI features people use themselves: AI chat, Test, restating a correction, splitting added text. Pipeline work and the public advisor keep the task routing. People follow their department's defaults until you give them their own.</p>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'accounts'])

<form class="card stack" method="post" action="{{ route('platform.ai.accounts.mode') }}" aria-labelledby="when-used">
    @csrf
    @method('put')
    <fieldset class="choice-list">
        <legend class="label" id="when-used">When a person's monthly budget is used</legend>
        @foreach (\App\Ai\AccountAi::MODES as $value => $label)
            <label class="choice">
                <input type="radio" name="mode" value="{{ $value }}" @checked($mode === $value)>
                <span class="row-main"><span class="row-title">{{ $label }}</span>
                    <span class="row-meta">{{ $value === 'pause' ? 'They are told why. A boost or a higher budget starts them again.' : 'Cheaper, and they are told why. It still costs: the company cap is the hard stop.' }}</span></span>
            </label>
        @endforeach
    </fieldset>
    <div class="form-actions"><button type="submit" class="btn btn-secondary">Save</button></div>
</form>

@if ($companies->isEmpty())
    <p class="card muted">No companies yet.</p>
@else
    <form class="card filters" method="get" action="{{ route('platform.ai.accounts') }}" aria-label="Choose the company">
        <div class="field">
            <label class="label" for="f-company">Company</label>
            <select class="input" id="f-company" name="company">
                @foreach ($companies as $choice)
                    <option value="{{ $choice->id }}" @selected($choice->id === $company->id)>{{ $choice->name }}</option>
                @endforeach
            </select>
        </div>
        <div class="form-actions">
            <button type="submit" class="btn btn-secondary">Show</button>
        </div>
    </form>
    @if ($requests > 0)
        <p class="alert alert-warning" role="status"><x-icon name="bolt" /><span>{{ $requests }} boost {{ $requests === 1 ? 'request is' : 'requests are' }} waiting in {{ $company->name }}. Open the company, then Boosts.</span></p>
    @endif

    <section class="stack-sm" aria-labelledby="departments">
        <div class="stack-xs">
            <h2 id="departments">Department defaults</h2>
            <p class="muted">Everyone in the department without their own settings uses these.</p>
        </div>
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">AI defaults by department in {{ $company->name }}</caption>
                <thead>
                    <tr><th scope="col">Department</th><th scope="col">Model</th><th scope="col">Effort · ceiling</th><th scope="col" class="num">Budget $</th><th scope="col"><span class="visually-hidden">Edit</span></th></tr>
                </thead>
                <tbody>
                    @foreach ($departments as $department)
                        <tr>
                            <th scope="row">{{ $department->name }}@if ($department->isRetired()) <span class="muted">· retired</span>@endif</th>
                            <td>{{ $modelName($department->aiModel) }}</td>
                            <td>{{ $steps[$department->ai_effort] ?? 'Task default' }} · {{ $steps[$department->ai_effort_ceiling] ?? 'no ceiling' }}</td>
                            <td class="num">{{ $department->ai_monthly_usd === null ? 'None' : number_format((float) $department->ai_monthly_usd, 2) }}</td>
                            <td><a class="btn btn-sm btn-ghost" href="{{ route('platform.ai.departments.show', $department) }}"><x-icon name="pencil" />Edit<span class="visually-hidden"> {{ $department->name }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="stack-sm" aria-labelledby="people">
        <h2 id="people">People</h2>
        @if ($rows->isEmpty())
            <p class="card muted">Nobody in {{ $company->name }} yet.</p>
        @else
            <div class="table-wrap">
                <table class="table">
                    <caption class="visually-hidden">AI settings of the people in {{ $company->name }}</caption>
                    <thead>
                        <tr><th scope="col">Person</th><th scope="col">Settings</th><th scope="col">Model</th><th scope="col">Effort · ceiling</th><th scope="col">Budget this month</th><th scope="col"><span class="visually-hidden">Open</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php($m = $row['membership'])
                            @php($s = $row['settings'])
                            <tr>
                                <th scope="row">
                                    <span class="row-main">
                                        <span>{{ $m->user->name }}</span>
                                        <span class="row-meta">{{ $m->isCeo() ? 'CEO' : ($m->department?->name ?? 'No department') }}@unless ($m->isActive()) · disabled @endunless</span>
                                    </span>
                                </th>
                                <td>
                                    @if ($s['source'] === 'own')<span class="chip chip-brass">Own</span>
                                    @elseif ($s['source'] === 'department')<span class="chip">Department</span>
                                    @else<span class="muted">None set</span>@endif
                                    @if ($row['boosts']->isNotEmpty())<span class="chip chip-success"><x-icon name="bolt" />Boost</span>@endif
                                </td>
                                <td>{{ $modelName($s['model']) }}</td>
                                <td>{{ $steps[$s['effort']] ?? 'Task default' }} · {{ $steps[$s['ceiling']] ?? 'no ceiling' }}</td>
                                <td>
                                    @if ($row['budget'] === null)
                                        <span class="muted">No budget · ${{ number_format($row['spent'], 2) }}</span>
                                    @else
                                        <span class="cap-state">
                                            <span @class(['chip', 'chip-danger' => $row['budget']['state'] === 'reached', 'chip-warning' => $row['budget']['state'] === 'alert', 'chip-success' => $row['budget']['state'] === 'ok'])>{{ $row['budget']['percent'] }} %</span>
                                            <span class="muted">${{ number_format($row['spent'], 2) }} of ${{ number_format($row['budget']['limit'], 2) }}</span>
                                        </span>
                                    @endif
                                </td>
                                <td><a class="btn btn-sm btn-ghost" href="{{ route('platform.ai.accounts.show', $m) }}"><x-icon name="arrow-right" />Open<span class="visually-hidden"> {{ $m->user->name }}</span></a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $people->links('pagination') }}
        @endif
    </section>
@endif
@endsection
