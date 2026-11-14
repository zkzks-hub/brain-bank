{{-- Platform: change an AI provider, replace its key or switch it off. --}}
@extends('shell')

@section('title', 'Edit '.$provider->name)

@section('content')
<a class="back-link" href="{{ route('platform.ai.show', $provider) }}"><x-icon name="arrow-left" />{{ $provider->name }}</a>
<div class="page-head">
    <h1>Edit provider</h1>
</div>

<form class="card form-card" method="post" action="{{ route('platform.ai.update', $provider) }}" novalidate>
    @csrf
    @method('put')
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    @include('platform.ai._fields', ['provider' => $provider])
    <div class="form-actions">
        <button type="submit" class="btn">Save</button>
        <a class="btn btn-ghost" href="{{ route('platform.ai.show', $provider) }}">Cancel</a>
    </div>
</form>
@endsection
