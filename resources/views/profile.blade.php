{{-- My profile (system plan 6.1), the shell: who I am here, what I can do, my recent activity, security. --}}
@extends('shell')

@section('title', 'My profile')

@section('content')
<div class="page-head">
    <div class="cluster">
        <span class="avatar avatar-lg" aria-hidden="true">{{ $user->initials() }}</span>
        <div class="stack-sm">
            <h1>{{ $user->name }}</h1>
            <div class="cluster">
                @if ($user->is_super_admin)
                    <span class="chip chip-brass"><x-icon name="award" />Super Admin</span>
                @elseif ($membership?->isCeo())
                    <span class="chip chip-brass"><x-icon name="award" />CEO</span>
                @elseif ($membership?->department)
                    <span class="chip">{{ $membership->department->name }}</span>
                @endif
                <span class="muted">{{ $user->email }}</span>
            </div>
        </div>
    </div>
    <a class="btn btn-secondary" href="{{ route('account.security') }}"><x-icon name="shield" />Security</a>
</div>

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About</h2>
            <dl class="details">
                @if ($company)
                    <div><dt>Company</dt><dd>{{ $company->name }}</dd></div>
                @endif
                @if ($membership)
                    <div><dt>Level</dt><dd>{{ $membership->levelLabel() }}</dd></div>
                    @unless ($membership->isCeo())
                        <div><dt>Department</dt><dd>{{ $membership->department?->name ?? 'None yet' }}</dd></div>
                    @endunless
                    <div><dt>Member since</dt><dd>{{ $membership->created_at->format('j M Y') }}</dd></div>
                @endif
                <div><dt>Last sign-in</dt><dd>{{ $user->last_sign_in_at ? $user->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Now' }}</dd></div>
                <div><dt>Two-step verification</dt><dd>{{ $user->hasTwoStep() ? 'On' : 'Off' }}</dd></div>
            </dl>
        </section>

        <section class="card stack" aria-labelledby="numbers">
            <h2 id="numbers">My work</h2>
            <p class="muted">Cards waiting for you, your numbers, the facts that carry your name, points and your AI budget appear here once reviewing starts.</p>
        </section>

        @if ($membership)
            <section class="card stack" aria-labelledby="can">
                <h2 id="can">What I can do in {{ $company->name }}</h2>
                @if ($membership->isCeo())
                    <p class="muted">Manage people and departments, and:</p>
                @endif
                @if ($switches->isEmpty())
                    <p class="muted">Nothing yet. Your CEO sets your department and permissions.</p>
                @else
                    <x-switches :selected="$membership->switches()" :readonly="true" />
                @endif
            </section>
        @elseif ($user->is_super_admin)
            <section class="card stack" aria-labelledby="can">
                <h2 id="can">What I can do</h2>
                <p class="muted">Everything, in every company: the Super Admin holds every permission.</p>
            </section>
        @endif
    </div>

    <section class="card stack" aria-labelledby="mine">
        <div class="card-head">
            <h2 id="mine">My activity</h2>
            @if ($company)
                <a class="btn btn-sm btn-ghost" href="{{ route('activity', ['person' => $user->id]) }}">All<x-icon name="arrow-right" /></a>
            @endif
        </div>
        @if ($activity->isEmpty())
            <p class="muted">Nothing recorded yet.</p>
        @else
            <ul class="list">
                @foreach ($activity as $entry)
                    <li><x-activity-entry :entry="$entry" /></li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
