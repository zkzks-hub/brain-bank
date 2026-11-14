@extends('layout')

@section('title', 'Home')

@section('content')
<section class="card stack measure">
    <h1>Welcome, {{ $user->name }}</h1>
    <p>You are signed in{{ $user->is_super_admin ? ' as Super Admin' : '' }}.</p>
    <div class="cluster">
        @if ($user->is_super_admin)
            <a class="btn btn-secondary" href="{{ route('design') }}">Design system</a>
        @endif
        <form method="post" action="{{ route('sign-out') }}">
            @csrf
            <button type="submit" class="btn btn-ghost"><x-icon name="sign-out" />Sign out</button>
        </form>
    </div>
</section>
@endsection
