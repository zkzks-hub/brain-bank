{{-- Platform: add an AI provider. A preset fills the form with the provider's documented values. --}}
@extends('shell')

@section('title', 'Add provider')

@section('content')
<a class="back-link" href="{{ route('platform.ai') }}"><x-icon name="arrow-left" />AI providers</a>
<div class="page-head">
    <h1>Add provider</h1>
</div>

<nav class="card stack-sm" aria-labelledby="presets">
    <h2 id="presets" class="label">Start from</h2>
    <div class="cluster">
        @foreach (\App\Ai\Providers::PRESETS as $key => $item)
            <a @class(['btn', 'btn-sm', 'btn-secondary' => $preset !== $key]) href="{{ route('platform.ai.create', ['preset' => $key]) }}" @if ($preset === $key) aria-current="true" @endif>{{ $item['label'] }}</a>
        @endforeach
    </div>
</nav>

<form class="card form-card" method="post" action="{{ route('platform.ai.store') }}" novalidate>
    @csrf
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    @include('platform.ai._fields', ['provider' => $provider])
    <div class="form-actions">
        <button type="submit" class="btn">Add provider</button>
        <a class="btn btn-ghost" href="{{ route('platform.ai') }}">Cancel</a>
    </div>
</form>
@endsection
