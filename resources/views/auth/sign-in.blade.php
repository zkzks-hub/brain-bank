@extends('layout')

@section('title', 'Sign in')

@section('body')
<div class="auth">
    <aside class="auth-panel">
        <x-brand variant="panel" size="lg" />
        <svg class="auth-motif" viewBox="0 0 352 248" aria-hidden="true" focusable="false">
            @foreach ([0, 1, 2, 3] as $row)
                @foreach ([0, 1, 2] as $col)
                    @php($x = 2 + $col * 118)
                    @php($y = 2 + $row * 62)
                    @php($kept = $row === 1 && $col === 1)
                    <rect class="{{ $kept ? 'drawer-kept' : 'drawer' }}" x="{{ $x }}" y="{{ $y }}" width="108" height="52" rx="8"/>
                    <rect class="{{ $kept ? 'pull-kept' : 'pull' }}" x="{{ $x + 38 }}" y="{{ $y + 24 }}" width="32" height="4" rx="2"/>
                @endforeach
            @endforeach
        </svg>
        <div class="auth-panel-copy">
            <p class="auth-tagline">Your team's knowledge, checked and kept in one place.</p>
            <p class="auth-note">Every answer shows its source and who approved it.</p>
        </div>
    </aside>

    <main id="main" class="auth-main">
        <div class="auth-top"><x-brand /></div>

        <form class="auth-form card card-raised stack" method="post" action="{{ route('sign-in') }}" novalidate>
            @csrf
            <div class="stack-sm">
                <h1>Sign in</h1>
                <p class="muted">Use the email address your invitation was sent to.</p>
            </div>

            @error('email')
                <div class="alert alert-error" id="sign-in-error" role="alert">
                    <x-icon name="alert-circle" />
                    <p>{{ $message }}</p>
                </div>
            @enderror

            <div class="field">
                <label class="label" for="email">Email</label>
                <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" autocomplete="username"
                       required maxlength="254" autofocus @error('email') aria-describedby="sign-in-error" aria-invalid="true" @enderror>
            </div>

            <div class="field">
                <label class="label" for="password">Password</label>
                <input class="input" id="password" name="password" type="password" autocomplete="current-password" required maxlength="1024">
            </div>

            <button type="submit" class="btn btn-block">Sign in</button>
            <p class="hint">Accounts are by invitation. Ask your administrator for access.</p>
        </form>
    </main>
</div>
@endsection
