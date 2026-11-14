{{-- Platform: add a company with its first contract. --}}
@extends('shell')

@section('title', 'New company')

@section('content')
<a class="back-link" href="{{ route('platform.companies') }}"><x-icon name="arrow-left" />Companies</a>
<div class="page-head">
    <h1>New company</h1>
</div>

<form class="card form-card" method="post" action="{{ route('platform.companies.store') }}" novalidate>
    @csrf
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    <fieldset class="form-section">
        <legend>Company</legend>
        <div class="form-row">
            <x-field name="name" label="Company name" :required="true" maxlength="120" autocomplete="organization" />
            <x-field name="slug" label="Short name" maxlength="64" autocomplete="off"
                hint="Lowercase letters, digits and dashes. Made from the name when empty." />
        </div>
    </fieldset>
    <fieldset class="form-section">
        <legend>First contract</legend>
        <p class="muted">The company's people can work while this contract is active and its dates cover the day.</p>
        @include('platform.contracts._fields', ['contract' => new \App\Models\Subscription(['starts_on' => today()]), 'withStatus' => false])
    </fieldset>
    <div class="form-actions">
        <button type="submit" class="btn">Add company</button>
        <a class="btn btn-ghost" href="{{ route('platform.companies') }}">Cancel</a>
    </div>
</form>
@endsection
