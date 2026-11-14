@extends('layout')

@section('title', 'Sign in')

@section('content')
<form class="card" method="post" action="{{ route('sign-in') }}" novalidate>
    @csrf
    <h1>Sign in</h1>

    @error('email')
        <p class="alert" id="sign-in-error" role="alert">{{ $message }}</p>
    @enderror

    <label for="email">Email</label>
    <input id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username"
           required maxlength="254" autofocus @error('email') aria-describedby="sign-in-error" aria-invalid="true" @enderror>

    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required maxlength="1024">

    <button type="submit">Sign in</button>
    <p class="hint">Accounts are by invitation. Ask your administrator for access.</p>
</form>
@endsection
