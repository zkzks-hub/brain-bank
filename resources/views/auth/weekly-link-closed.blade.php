@extends('auth.frame')

@section('title', 'Weekly email link')

@section('form')
<div class="auth-form card card-raised stack">
    <div class="stack-sm">
        <h1>This link no longer works</h1>
        <p class="muted">The link in a weekly email signs you in once and works for {{ \App\Knowledge\WeeklyEmails::LINK_HOURS }} hours.
            A newer weekly email, a new password or a disabled account also ends it.</p>
    </div>
    <p><a class="btn btn-block" href="{{ url('/') }}">Sign in with your password</a></p>
    <p class="hint">Your cards are on <strong>Review</strong> once you are signed in.</p>
</div>
@endsection
