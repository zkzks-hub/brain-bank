@extends('auth.frame')

@section('title', 'Sign in')

@section('form')
<form class="auth-form card card-raised stack" method="post" action="{{ route('sign-in') }}" novalidate>
    @csrf
    <div class="stack-sm">
        <h1>Sign in</h1>
        <p class="muted">Use the email address your invitation was sent to.</p>
    </div>

    @include('auth._alerts')

    <div class="field">
        <label class="label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username"
               required maxlength="254" @unless (old('email')) autofocus @endunless @error('email') aria-describedby="form-error" aria-invalid="true" @enderror>
    </div>

    <div class="field">
        <label class="label" for="password">Password</label>
        <input class="input" id="password" name="password" type="password" autocomplete="current-password" required maxlength="1024" @if (old('email')) autofocus @endif>
    </div>

    <button type="submit" class="btn btn-block">Sign in</button>
    <p class="hint"><a href="{{ route('password.request') }}">Forgot your password?</a> Accounts are by invitation; ask your administrator for access.</p>
    @include('auth._privacy-notice')
</form>
@endsection
