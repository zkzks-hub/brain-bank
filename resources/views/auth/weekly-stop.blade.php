{{-- Stop the weekly email from its link, signed in or not (WeeklyEmailController). --}}
@extends('auth.frame')

@section('title', 'Weekly email')

@section('form')
<div class="auth-form card card-raised stack">
    <div class="stack-sm">
        <p class="eyebrow">Weekly email</p>
        @if ($done)
            <h1>Weekly emails stopped</h1>
            <p class="muted" role="status">{{ $user->name }} gets no weekly email about cards waiting any more.</p>
        @elseif ($stopped)
            <h1>Weekly emails are off</h1>
            <p class="muted">{{ $user->name }} gets no weekly email about cards waiting.</p>
        @else
            <h1>Stop weekly emails?</h1>
            <p class="muted">{{ $user->name }} gets an email once a week when cards wait for them. Stop it for every company?</p>
        @endif
    </div>
    @unless ($stopped)
        <form method="post" action="{{ request()->getRequestUri() }}">
            <button type="submit" class="btn btn-block">Stop weekly emails</button>
        </form>
    @endunless
    <p class="hint">You can turn it on again, or choose another day and hour, on your profile: sign in, open your initials, then <strong>My profile</strong>, <strong>Weekly email</strong>.</p>
</div>
@endsection
