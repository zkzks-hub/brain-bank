{{-- The sign-in link of a weekly email (WeeklyEmailController): one button, so mail scanners that open links use nothing up. --}}
@extends('auth.frame')

@section('title', 'Sign in from your weekly email')

@section('form')
<div class="auth-form card card-raised stack">
    <div class="stack-sm">
        <p class="eyebrow">Weekly email</p>
        <h1>Review your cards</h1>
        @if ($other)
            <p class="muted">This link is for {{ $user->name }}, but this browser is signed in as {{ $other->name }}.</p>
        @else
            <p class="muted">Sign in as <strong>{{ $user->name }}</strong> ({{ $user->email }}) and open your cards in {{ $row->tenant->name }}.
                The link works once and until {{ $row->link_expires_at->format('j M Y, H:i') }} UTC.</p>
        @endif
    </div>

    @if ($other)
        <p>Sign out first, then open the link from your email again. Or go on as {{ $other->name }}.</p>
        <div class="cluster">
            <form method="post" action="{{ route('sign-out') }}">
                @csrf
                <button type="submit" class="btn btn-secondary">Sign out</button>
            </form>
            <a class="btn btn-ghost" href="{{ url('/') }}">Go on as {{ $other->name }}</a>
        </div>
    @else
        <form class="stack" method="post" action="{{ route('weekly-link.use', $token) }}">
            @csrf
            @if ($user->hasTwoStep())
                <p class="hint">Your account uses two-step verification, so the next page asks for your code.</p>
            @endif
            <button type="submit" class="btn btn-block">Sign in and review</button>
        </form>
        <p class="hint">Not you, or on a shared computer? <a href="{{ url('/') }}">Sign in with your password</a> instead.</p>
    @endif
    @include('auth._privacy-notice')
</div>
@endsection
