{{-- Platform: one person's AI settings in one company (plan 8.7): own settings or the department's, this month's
     budget, boosts, and a try of their AI features. Super Admin only. --}}
@extends('shell')

@section('title', $membership->user->name.' · AI')

@section('content')
@php
    $steps = \App\Ai\Providers::EFFORT;
    $own = old('source', $membership->ai_custom ? 'own' : 'department') === 'own';
    $department = $membership->department;
@endphp
<a class="back-link" href="{{ route('platform.ai.accounts', ['company' => $membership->tenant_id]) }}"><x-icon name="arrow-left" />AI per account</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $membership->user->name }}</h1>
        <div class="cluster">
            <span class="chip">{{ $membership->tenant->name }}</span>
            <span class="muted">{{ $membership->isCeo() ? 'CEO' : ($department?->name ?? 'No department') }}</span>
            <a href="{{ route('platform.accounts.show', $membership->user) }}">Account</a>
        </div>
    </div>
</div>

@error('boost')
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
@enderror

<div class="person-grid">
    <form class="card form-card stack" method="post" action="{{ route('platform.ai.accounts.update', $membership) }}" novalidate aria-labelledby="settings">
        @csrf
        @method('put')
        <h2 id="settings">AI settings</h2>
        @if ($errors->hasAny(['ai_model_id', 'ai_effort', 'ai_effort_ceiling', 'ai_monthly_usd']))
            <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
        @endif
        <fieldset class="choice-list">
            <legend class="label">Settings come from</legend>
            <label class="choice">
                <input type="radio" name="source" value="department" @checked(! $own)>
                <span class="row-main"><span class="row-title">{{ $department ? $department->name.' defaults' : 'No department: none' }}</span>
                    <span class="row-meta">
                        @if ($department)
                            {{ $department->aiModel?->label ?? 'Task routing' }} · {{ $steps[$department->ai_effort] ?? 'task default' }} · ceiling {{ $steps[$department->ai_effort_ceiling] ?? 'none' }} · budget {{ $department->ai_monthly_usd === null ? 'none' : '$'.number_format((float) $department->ai_monthly_usd, 2) }}
                        @else
                            Task routing and each task's effort, no ceiling, no budget.
                        @endif
                    </span></span>
            </label>
            <label class="choice">
                <input type="radio" name="source" value="own" @checked($own)>
                <span class="row-main"><span class="row-title">Own settings</span><span class="row-meta">The fields below. Changing the department's defaults no longer changes this person.</span></span>
            </label>
        </fieldset>
        @include('platform.ai._account-fields', ['holder' => $membership, 'models' => $models])
        @if ($models->isEmpty())
            <p class="hint">No model can be chosen yet: a provider needs "may receive internal knowledge" on, and {{ $membership->tenant->name }} must allow it on the company page.</p>
        @endif
        <div class="form-actions">
            <button type="submit" class="btn">Save AI settings</button>
        </div>
    </form>

    <div class="stack-lg">
        <section class="card stack" aria-labelledby="month">
            <h2 id="month">{{ now()->format('F Y') }}</h2>
            @if ($budget)
                <x-meter :parts="[['value' => min($budget['spent'], $budget['limit']), 'label' => 'spent', 'class' => $budget['state'] === 'ok' ? 'meter-a' : 'meter-b'], ['value' => max(0, $budget['limit'] - $budget['spent']), 'label' => 'left', 'class' => 'meter-c']]"
                    :label="'$'.number_format($budget['spent'], 2).' of $'.number_format($budget['limit'], 2).' spent'" />
                <p>${{ number_format($budget['spent'], 2) }} of ${{ number_format($budget['limit'], 2) }} ({{ $budget['percent'] }} %).
                    @if ($budget['state'] === 'reached') Used: {{ $mode === 'pause' ? 'their AI features are paused.' : 'they run at Light effort.' }} @endif</p>
            @else
                <p>${{ number_format($spent, 2) }} spent. No budget.</p>
            @endif
            <p class="hint">Boosts are not counted here. <a href="{{ route('platform.ai.calls', ['company' => $membership->tenant_id]) }}">Calls</a></p>
        </section>

        <section class="card stack" aria-labelledby="try">
            <h2 id="try">Try as {{ $membership->user->name }}</h2>
            <p class="muted">Sends the "Answer a question" sample with this person's model, effort, budget and boosts. It costs what a real request costs and counts toward the company's cap, but not toward their budget or a boost. The calls are marked as your try and the company log records it. It stops after {{ \App\Ai\TryGuard::seconds() }} seconds. The sample holds no company data.</p>
            <form method="post" action="{{ route('platform.ai.accounts.try', $membership) }}">
                @csrf
                <button type="submit" class="btn btn-secondary"><x-icon name="arrow-right" />Try</button>
            </form>
            @if ($tried)
                <dl class="details">
                    <div><dt>Result</dt><dd>{{ $tried['ok'] ? 'Valid data' : $tried['error'] }}</dd></div>
                    @if ($tried['model'])<div><dt>Model</dt><dd>{{ $tried['model'] }}</dd></div>@endif
                    @if ($tried['effort'])<div><dt>Effort</dt><dd>{{ $steps[$tried['effort']] ?? $tried['effort'] }}</dd></div>@endif
                    <div><dt>Cost</dt><dd>${{ number_format($tried['cost'], 4) }} · {{ $tried['requests'] }} {{ $tried['requests'] === 1 ? 'request' : 'requests' }}</dd></div>
                    @if ($tried['notice'])<div><dt>They would see</dt><dd>{{ $tried['notice'] }}</dd></div>@endif
                </dl>
            @endif
        </section>
    </div>
</div>

<div class="person-grid">
    <section class="card stack" aria-labelledby="boosts">
        <h2 id="boosts">Boosts</h2>
        @if ($boosts->isEmpty())
            <p class="muted">None yet.</p>
        @else
            <ul class="list">
                @foreach ($boosts as $boost)
                    @include('boosts._row', ['boost' => $boost, 'actions' => true, 'person' => false])
                @endforeach
            </ul>
        @endif
        @if ($boosts->where('status', 'requested')->isNotEmpty())
            <p class="hint">Answer requests on the company's Boosts screen.</p>
        @endif
    </section>

    <section class="card stack" aria-labelledby="grant">
        <h2 id="grant">Grant a boost</h2>
        @if ($membership->isActive())
            @include('boosts._grant-form', ['boost' => null, 'people' => null, 'membership' => $membership, 'models' => $models])
        @else
            <p class="muted">This person is disabled in the company.</p>
        @endif
    </section>
</div>
@endsection
