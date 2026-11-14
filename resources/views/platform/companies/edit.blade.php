{{-- Platform: rename a company or change its short name. --}}
@extends('shell')

@section('title', 'Edit '.$company->name)

@section('content')
<a class="back-link" href="{{ route('platform.companies.show', $company) }}"><x-icon name="arrow-left" />{{ $company->name }}</a>
<div class="page-head">
    <h1>Edit company</h1>
</div>

<form class="card form-card" method="post" action="{{ route('platform.companies.update', $company) }}" novalidate>
    @csrf
    @method('put')
    <div class="form-row">
        <x-field name="name" label="Company name" :value="$company->name" :required="true" maxlength="120" autocomplete="organization" />
        <x-field name="slug" label="Short name" :value="$company->slug" :required="true" maxlength="64" autocomplete="off"
            hint="Lowercase letters, digits and dashes." />
    </div>
    <div class="form-actions">
        <button type="submit" class="btn">Save</button>
        <a class="btn btn-ghost" href="{{ route('platform.companies.show', $company) }}">Cancel</a>
    </div>
</form>
@endsection
