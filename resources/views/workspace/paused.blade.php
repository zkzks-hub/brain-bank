{{--
    Shown instead of the app to a member whose company has no running contract,
    or who belongs to no company. Data is kept. They can switch company or sign out.
--}}
@extends('layout')

@section('title', 'Access paused')

@section('content')
@php($tenant = $workspace->tenant)
<section class="card card-raised stack measure" aria-labelledby="paused">
    <span class="summary-mark summary-mark-paused"><x-icon name="pause" /></span>
    @if ($tenant)
        <h1 id="paused">Access to {{ $tenant->name }} is paused</h1>
        <p>Your company's {{ config('app.name') }} subscription is not active today. Nothing is lost: your work and your company's knowledge are kept.</p>
        <p class="muted">Ask the person who looks after your company's account to renew it.</p>
    @else
        <h1 id="paused">Your account has no workspace</h1>
        <p class="muted">It is not part of an active company yet. Ask the person who invited you.</p>
    @endif

    @if ($workspace->others()->isNotEmpty())
        <div class="stack-sm">
            <h2 class="eyebrow">Your other companies</h2>
            @foreach ($workspace->others() as $other)
                <form method="post" action="{{ route('workspace.switch') }}">
                    @csrf
                    <button type="submit" class="btn btn-secondary" name="company" value="{{ $other->id }}"><x-icon name="building" />{{ $other->name }}</button>
                </form>
            @endforeach
        </div>
    @endif

    <div class="cluster">
        <a class="btn btn-secondary" href="{{ route('help.show', 'roles-and-access') }}#when-access-is-paused"><x-icon name="help" />Help</a>
        <form method="post" action="{{ route('sign-out') }}">
            @csrf
            <button type="submit" class="btn btn-ghost"><x-icon name="sign-out" />Sign out</button>
        </form>
    </div>
</section>
@endsection
