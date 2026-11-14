{{-- Platform: the AI providers the platform can call, with their models and last connection test. Super Admin only. --}}
@extends('shell')

@section('title', 'AI providers')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>AI providers</h1>
        <p class="muted measure">Every company's AI work goes through these. Keys are stored encrypted and are never shown again after you save them.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn" href="{{ route('platform.ai.create') }}"><x-icon name="plus" />Add provider</a>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'providers'])

@if ($providers->isEmpty())
    <section class="card empty stack">
        <h2>No providers yet</h2>
        <p class="muted">Add OpenAI, DeepSeek or Anthropic with an API key from the provider's own dashboard.</p>
    </section>
@else
    <div class="table-wrap">
        <table class="table">
            <caption class="visually-hidden">AI providers</caption>
            <thead>
                <tr>
                    <th scope="col">Provider</th>
                    <th scope="col">Models in use</th>
                    <th scope="col">Internal knowledge</th>
                    <th scope="col">Last test</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($providers as $provider)
                    <tr>
                        <td>
                            <span class="row-main">
                                <a href="{{ route('platform.ai.show', $provider) }}">{{ $provider->name }}</a>
                                <span class="row-meta">{{ \App\Ai\Providers::KINDS[$provider->kind] ?? $provider->kind }} · {{ parse_url($provider->base_url, PHP_URL_HOST) }}</span>
                            </span>
                        </td>
                        <td class="num">{{ $provider->active_models_count }}</td>
                        <td>
                            @if ($provider->internal_knowledge)
                                <span class="chip chip-brass"><x-icon name="shield" />Allowed</span>
                            @else
                                <span class="muted">Not allowed</span>
                            @endif
                        </td>
                        <td>@include('platform.ai._test-state', ['provider' => $provider])</td>
                        <td>
                            @if ($provider->active)
                                <span class="chip chip-success"><x-icon name="check-circle" />In use</span>
                            @else
                                <span class="chip"><x-icon name="pause" />Off</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
