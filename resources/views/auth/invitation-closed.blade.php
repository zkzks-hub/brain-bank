@extends('auth.frame')

@section('title', 'Invitation link')

@section('form')
<div class="auth-form card card-raised stack">
    <div class="stack-sm">
        <h1>This link no longer works</h1>
        <p class="muted">Invitation links work once and for 72 hours. Ask the person who invited you to send a new one.</p>
    </div>
    <p>Already set your password? <a href="{{ url('/') }}">Sign in</a>.</p>
</div>
@endsection
