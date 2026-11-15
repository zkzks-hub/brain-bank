{{-- Stop notification emails from their link, signed in or not (NoticeController). The bell stays. --}}
@extends('auth.frame')

@section('title', 'Notification emails')

@section('form')
<div class="auth-form card card-raised stack">
    <div class="stack-sm">
        <p class="eyebrow">Notification emails</p>
        @if ($done)
            <h1>Notification emails stopped</h1>
            <p class="muted" role="status">{{ $user->name }} gets no notification emails any more. Everything still shows under the bell after signing in.</p>
        @elseif ($stopped)
            <h1>Notification emails are off</h1>
            <p class="muted">{{ $user->name }} gets no notification emails. Everything shows under the bell after signing in.</p>
        @else
            <h1>Stop notification emails?</h1>
            <p class="muted">{{ $user->name }} gets emails about tasks and decisions that concern them. Stop them? The bell keeps every notification.</p>
        @endif
    </div>
    @unless ($stopped)
        <form method="post" action="{{ request()->getRequestUri() }}">
            <button type="submit" class="btn btn-block">Stop notification emails</button>
        </form>
    @endunless
    <p class="hint">You can choose emails again (right away, a daily or a weekly digest) on your profile: sign in, open your initials, then <strong>My profile</strong>, <strong>Notifications</strong>.</p>
</div>
@endsection
