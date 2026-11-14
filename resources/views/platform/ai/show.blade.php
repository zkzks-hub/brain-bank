{{-- Platform: one AI provider with its connection test and its models. --}}
@extends('shell')

@section('title', $provider->name)

@section('content')
<a class="back-link" href="{{ route('platform.ai') }}"><x-icon name="arrow-left" />AI providers</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $provider->name }}</h1>
        <div class="cluster">
            @if ($provider->active)
                <span class="chip chip-success"><x-icon name="check-circle" />In use</span>
            @else
                <span class="chip"><x-icon name="pause" />Off</span>
            @endif
            @include('platform.ai._test-state', ['provider' => $provider])
        </div>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-ghost" href="{{ route('platform.ai.edit', $provider) }}"><x-icon name="pencil" />Edit</a>
        <form method="post" action="{{ route('platform.ai.test', $provider) }}">
            @csrf
            <button type="submit" class="btn btn-secondary"><x-icon name="plug" />Test connection</button>
        </form>
        <a class="btn" href="{{ route('platform.ai.models.create', $provider) }}"><x-icon name="plus" />Add model</a>
    </div>
</div>

@if ($provider->tested_at && ! $provider->test_ok)
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>The last test failed.</strong> {{ \Illuminate\Support\Str::after($provider->test_note, 'Failed. ') }}</span></p>
@endif

<section class="card stack" aria-labelledby="details">
    <h2 id="details">Details</h2>
    <dl class="details">
        <div><dt>Type</dt><dd>{{ \App\Ai\Providers::KINDS[$provider->kind] ?? $provider->kind }}</dd></div>
        <div><dt>Address</dt><dd>{{ $provider->base_url }}</dd></div>
        <div><dt>API key</dt><dd>{{ $provider->hasKey() ? 'Saved, ends in '.$provider->key_hint : 'Not saved' }}</dd></div>
        <div><dt>Internal knowledge</dt><dd>{{ $provider->internal_knowledge ? 'May receive it' : 'Not allowed' }}</dd></div>
        @if ($provider->kind === 'openai_compatible')
            <div><dt>Output limit field</dt><dd>{{ $provider->option('limit_field', 'max_tokens') }}</dd></div>
            <div><dt>Effort field</dt><dd>{{ $provider->option('effort_field') ?: 'None' }}</dd></div>
            <div><dt>JSON mode</dt><dd>{{ \App\Ai\Providers::JSON_MODES[$provider->option('json_mode', '')] ?? 'None' }}</dd></div>
        @endif
        <div><dt>Time limit</dt><dd>{{ $provider->option('timeout', \App\Ai\Providers::DEFAULT_TIMEOUT) }} seconds</dd></div>
    </dl>
    @if ($provider->tested_at && $provider->test_ok)
        <p class="hint">{{ $provider->test_note }}</p>
    @endif
</section>

<section class="stack" aria-labelledby="models">
    <h2 id="models">Models</h2>
    @if ($models->isEmpty())
        <p class="muted">No models yet. Add the ones you want to route work to, with their prices from the provider's price page.</p>
    @else
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Model</th>
                        <th scope="col" class="num">Input $/M</th>
                        <th scope="col" class="num">Output $/M</th>
                        <th scope="col">Effort: Light · Standard · Deep · Maximum</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($models as $model)
                        <tr>
                            <td><span class="row-main"><span class="row-title">{{ $model->label }}</span><span class="row-meta">{{ $model->model }}</span></span></td>
                            <td class="num">{{ rtrim(rtrim($model->input_price, '0'), '.') ?: '0' }}</td>
                            <td class="num">{{ rtrim(rtrim($model->output_price, '0'), '.') ?: '0' }}</td>
                            <td>{{ collect(array_keys(\App\Ai\Providers::EFFORT))->map(fn ($step) => $model->effortFor($step) ?? '—')->implode(' · ') }}</td>
                            <td>
                                @if ($model->active)
                                    <span class="chip chip-success">In use</span>
                                @else
                                    <span class="chip">Off</span>
                                @endif
                            </td>
                            <td class="num"><a class="btn btn-sm btn-ghost" href="{{ route('platform.ai.models.edit', [$provider, $model]) }}"><x-icon name="pencil" />Edit<span class="visually-hidden"> {{ $model->label }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</section>
@endsection
