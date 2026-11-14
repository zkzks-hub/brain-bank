{{-- Platform: invite a person into a company with a level. --}}
@extends('shell')

@section('title', 'Invite to '.$company->name)

@section('content')
<a class="back-link" href="{{ route('platform.companies.show', $company) }}"><x-icon name="arrow-left" />{{ $company->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Invite a person</h1>
        <p class="muted measure">They get an email with a link to set a password. The link works once, for 72 hours. Someone who already has an account gets access to {{ $company->name }} at once.</p>
    </div>
</div>

<form class="card form-card" method="post" action="{{ route('platform.invitations.store', $company) }}" novalidate>
    @csrf
    <div class="form-row">
        <x-field name="name" label="Name" :required="true" maxlength="120" autocomplete="off" />
        <x-field name="email" label="Email" type="email" :required="true" maxlength="254" autocomplete="off" />
    </div>
    <fieldset class="choice-list" @error('level') aria-describedby="f-level-error" @enderror>
        <legend class="label">Level</legend>
        @foreach (\App\Models\Membership::LEVELS as $value => $label)
            <label class="choice">
                <input type="radio" name="level" value="{{ $value }}" @checked(old('level', 'member') === $value)>
                <span class="row-main">
                    <span class="row-title">{{ $label }}</span>
                    <span class="row-meta">{{ $value === 'ceo'
                        ? 'Sees everything in the company and manages its people. Must use an authenticator app.'
                        : 'Reviews and works on the knowledge their permissions allow.' }}</span>
                </span>
            </label>
        @endforeach
        @error('level')
            <p class="field-error" id="f-level-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </fieldset>
    <div class="form-actions">
        <button type="submit" class="btn"><x-icon name="mail" />Send the invitation</button>
        <a class="btn btn-ghost" href="{{ route('platform.companies.show', $company) }}">Cancel</a>
    </div>
</form>
@endsection
