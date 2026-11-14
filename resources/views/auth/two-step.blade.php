@extends('auth.frame')

@section('title', 'Verification code')

@section('form')
<form class="auth-form card card-raised stack" method="post" action="{{ route('two-step.verify') }}" novalidate>
    @csrf
    <div class="stack-sm">
        <h1>Enter your code</h1>
        <p class="muted">Open the authenticator app on your phone and enter the 6-digit code for {{ config('app.name') }}.</p>
    </div>

    @include('auth._alerts', ['field' => 'code'])

    <div class="field">
        <label class="label" for="code">Verification code</label>
        <input class="input" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code"
               required maxlength="20" autofocus aria-describedby="code-hint @error('code') form-error @enderror" @error('code') aria-invalid="true" @enderror>
        <p class="hint" id="code-hint">Lost your phone? Enter one of your recovery codes instead, like <span class="nowrap">ab12c-3de4f</span>.</p>
    </div>

    <button type="submit" class="btn btn-block">Continue</button>
    <p class="hint"><a href="{{ url('/') }}">Back to sign in</a></p>
</form>
@endsection
