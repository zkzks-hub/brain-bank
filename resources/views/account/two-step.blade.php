{{-- Turn on two-step verification: scan, confirm with a code, then the recovery codes. --}}
@extends('shell')

@section('title', 'Set up two-step verification')

@section('content')
@unless ($required)
    <a class="back-link" href="{{ route('account.security') }}"><x-icon name="arrow-left" />Security</a>
@endunless
<div class="page-head">
    <div class="stack-sm">
        <h1>Set up two-step verification</h1>
        <p class="muted measure">After your password, each sign-in will ask for a 6-digit code from an app on your phone.</p>
    </div>
</div>

@if ($required)
    <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>Your account needs this before you continue.</strong> Accounts that see a whole company or the platform must use an authenticator app.</span></p>
@endif

<div class="card form-card">
    <ol class="stack-lg setup-steps">
        <li class="stack-sm">
            <h2>1. Add {{ config('app.name') }} to your authenticator app</h2>
            <p>Use any authenticator app, for example Google Authenticator, Microsoft Authenticator or 1Password. Add an account and scan this code.</p>
            <div class="qr">{!! $qr !!}</div>
            <p class="hint">Cannot scan? Choose to enter a setup key and type: <code class="setup-key">{{ $key }}</code> (time-based). On this phone, <a href="{{ $uri }}">open the app directly</a>.</p>
        </li>
        <li>
            <form class="stack-sm" method="post" action="{{ route('account.two-step.store') }}" novalidate>
                @csrf
                <h2>2. Enter the code the app shows</h2>
                <div class="field">
                    <label class="label" for="code">6-digit code</label>
                    <input class="input input-code" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" required maxlength="7"
                           @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
                    @error('code')
                        <p class="field-error" id="code-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-actions"><button type="submit" class="btn"><x-icon name="shield" />Turn on</button></div>
            </form>
        </li>
    </ol>
</div>
@endsection
