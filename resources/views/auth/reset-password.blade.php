@extends('auth.frame')

@section('title', 'Choose a new password')

@section('form')
<form class="auth-form card card-raised stack" method="post" action="{{ route('password.update') }}" novalidate>
    @csrf
    <input type="hidden" name="token" value="{{ $token }}">
    <div class="stack-sm">
        <h1>Choose a new password</h1>
        <p class="muted">Your other sessions are signed out when you save it.</p>
    </div>

    @include('auth._alerts')

    <div class="field">
        <label class="label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" value="{{ old('email', $email) }}" autocomplete="username" required maxlength="254">
    </div>

    @include('auth._new-password')

    <button type="submit" class="btn btn-block">Save the new password</button>
    <p class="hint"><a href="{{ route('password.request') }}">Ask for a new link</a></p>
</form>
@endsection
