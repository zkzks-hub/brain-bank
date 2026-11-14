@extends('auth.frame')

@section('title', 'Forgot your password')

@section('form')
<form class="auth-form card card-raised stack" method="post" action="{{ route('password.email') }}" novalidate>
    @csrf
    <div class="stack-sm">
        <h1>Set a new password</h1>
        <p class="muted">Enter the email you sign in with. We will send a link to choose a new password.</p>
    </div>

    @include('auth._alerts')

    <div class="field">
        <label class="label" for="email">Email</label>
        <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username"
               required maxlength="254" autofocus @error('email') aria-describedby="form-error" aria-invalid="true" @enderror>
    </div>

    <button type="submit" class="btn btn-block">Send the link</button>
    <p class="hint"><a href="{{ url('/') }}">Back to sign in</a></p>
</form>
@endsection
