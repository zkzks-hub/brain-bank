@extends('auth.frame')

@section('title', 'Join '.$invitation->tenant->name)

@section('form')
@php($level = \App\Models\Membership::LEVELS[$invitation->level] ?? $invitation->level)
<form class="auth-form card card-raised stack" method="post" action="{{ route('invitation.accept', $token) }}" novalidate>
    @csrf
    <div class="stack-sm">
        <p class="eyebrow">Invitation</p>
        <h1>Join {{ $invitation->tenant->name }}</h1>
        <p class="muted">You are invited as {{ $level }}. This link works once and until {{ $invitation->expires_at->format('j M Y, H:i') }} UTC.</p>
    </div>

    @if ($hasAccount)
        <p>You already have an account with <strong>{{ $invitation->email }}</strong>. Accept to add {{ $invitation->tenant->name }} to your workspaces; your password stays the same.</p>
        <button type="submit" class="btn btn-block">Accept the invitation</button>
    @else
        <div class="field">
            <label class="label" for="invite-email">Email</label>
            <input class="input" id="invite-email" type="email" value="{{ $invitation->email }}" autocomplete="username" readonly>
        </div>
        <x-field name="name" label="Your name" :value="$invitation->name" :required="true" maxlength="120" autocomplete="name"
            hint="As colleagues will see it." />
        @include('auth._new-password', ['label' => 'Choose a password'])
        <button type="submit" class="btn btn-block">Set password and sign in</button>
    @endif
    @include('auth._privacy-notice')
</form>
@endsection
