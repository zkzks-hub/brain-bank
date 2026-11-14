{{-- Platform: add or change a contract of a company. --}}
@extends('shell')

@section('title', ($contract->exists ? 'Edit contract' : 'New contract').' · '.$company->name)

@section('content')
<a class="back-link" href="{{ route('platform.companies.show', $company) }}"><x-icon name="arrow-left" />{{ $company->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $contract->exists ? 'Edit contract' : 'New contract' }}</h1>
        <p class="muted">{{ $contract->exists ? 'Every change is written to the company\'s activity log.' : 'For a renewal, start the day after the current contract ends.' }}</p>
    </div>
</div>

<form class="card form-card" method="post" novalidate
    action="{{ $contract->exists ? route('platform.contracts.update', [$company, $contract]) : route('platform.contracts.store', $company) }}">
    @csrf
    @if ($contract->exists)
        @method('put')
    @endif
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    @include('platform.contracts._fields', ['contract' => $contract, 'withStatus' => true])
    <p class="hint">Source: offline contract, entered by hand.</p>
    <div class="form-actions">
        <button type="submit" class="btn">{{ $contract->exists ? 'Save contract' : 'Add contract' }}</button>
        <a class="btn btn-ghost" href="{{ route('platform.companies.show', $company) }}">Cancel</a>
    </div>
</form>
@endsection
