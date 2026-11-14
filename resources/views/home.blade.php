@extends('layout')

@section('title', 'Home')

@section('content')
<section class="card">
    <h1>Welcome, {{ $user->name }}</h1>
    <p>You are signed in{{ $user->is_super_admin ? ' as Super Admin' : '' }}.</p>
    <form method="post" action="{{ route('sign-out') }}">
        @csrf
        <button type="submit" class="secondary">Sign out</button>
    </form>
</section>
@endsection
