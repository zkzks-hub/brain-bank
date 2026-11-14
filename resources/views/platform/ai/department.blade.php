{{-- Platform: a department's AI defaults (plan 8.7). Super Admin only. --}}
@extends('shell')

@section('title', $department->name.' · AI')

@section('content')
<a class="back-link" href="{{ route('platform.ai.accounts', ['company' => $department->tenant_id]) }}"><x-icon name="arrow-left" />AI per account</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $department->name }}</h1>
        <div class="cluster">
            <span class="chip">{{ $department->tenant->name }}</span>
            <span class="muted">{{ $following }} {{ $following === 1 ? 'person follows' : 'people follow' }} these defaults</span>
        </div>
    </div>
</div>

<form class="card form-card stack" method="post" action="{{ route('platform.ai.departments.update', $department) }}" novalidate aria-labelledby="defaults">
    @csrf
    @method('put')
    <h2 id="defaults">AI defaults</h2>
    <p class="muted">Used by everyone in {{ $department->name }} who has no settings of their own. The budget is per person, not shared.</p>
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    @include('platform.ai._account-fields', ['holder' => $department, 'models' => $models])
    <div class="form-actions">
        <button type="submit" class="btn">Save defaults</button>
    </div>
</form>
@endsection
