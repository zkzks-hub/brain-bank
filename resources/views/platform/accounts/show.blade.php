{{-- Platform: one account, its companies, disable or enable it everywhere, reset two-step, its activity. --}}
@extends('shell')

@section('title', $account->name)

@section('content')
<a class="back-link" href="{{ route('platform.accounts') }}"><x-icon name="arrow-left" />Accounts</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $account->name }}</h1>
        <div class="cluster">
            @if ($account->is_super_admin)
                <span class="chip chip-brass"><x-icon name="award" />Super Admin</span>
            @endif
            @if ($account->isActive())
                <span class="chip chip-success"><x-icon name="check-circle" />Active</span>
            @else
                <span class="chip chip-danger"><x-icon name="lock" />Disabled</span>
            @endif
            <span class="muted">{{ $account->email }}</span>
        </div>
    </div>
</div>

@error('account')
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
@enderror

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="about">
            <h2 id="about">About</h2>
            <dl class="details">
                <div><dt>Account since</dt><dd>{{ $account->created_at->format('j M Y') }}</dd></div>
                <div><dt>Last sign-in</dt><dd>{{ $account->last_sign_in_at ? $account->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Never' }}</dd></div>
                <div><dt>Two-step verification</dt><dd>{{ $account->hasTwoStep() ? 'On' : ($account->requiresTwoStep() ? 'Required, not set up yet' : 'Off') }}</dd></div>
            </dl>
        </section>

        <section class="card stack" aria-labelledby="companies">
            <h2 id="companies">Companies</h2>
            @if ($account->memberships->isEmpty())
                <p class="muted">{{ $account->is_super_admin ? 'The Super Admin opens every company from the platform.' : 'Not in any company.' }}</p>
            @else
                <ul class="list">
                    @foreach ($account->memberships as $membership)
                        <li class="row">
                            <span class="row-main">
                                <span class="row-title">{{ $membership->tenant->name }}</span>
                                <span class="row-meta">{{ $membership->levelLabel() }}@if ($membership->department) · {{ $membership->department->name }}@endif @unless ($membership->isActive()) · Disabled @endunless</span>
                            </span>
                            <a class="btn btn-sm btn-ghost" href="{{ route('platform.ai.accounts.show', $membership) }}"><x-icon name="plug" />AI<span class="visually-hidden"> settings in {{ $membership->tenant->name }}</span></a>
                            <form method="post" action="{{ route('workspace.switch') }}">
                                @csrf
                                <input type="hidden" name="next" value="/people/{{ $membership->id }}">
                                <button type="submit" class="btn btn-sm btn-secondary" name="company" value="{{ $membership->tenant_id }}"><x-icon name="arrow-right" />Manage<span class="visually-hidden"> in {{ $membership->tenant->name }}</span></button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        @unless ($account->is_super_admin)
            <section class="card stack" aria-labelledby="actions">
                <h2 id="actions">Account</h2>
                @if ($account->isActive())
                    <p class="muted">Disabling stops sign-in everywhere and ends open sessions and password links at once. Nothing is deleted.</p>
                    <form method="post" action="{{ route('platform.accounts.disable', $account) }}">
                        @csrf
                        <button type="submit" class="btn btn-danger"><x-icon name="lock" />Disable the account</button>
                    </form>
                @else
                    <form method="post" action="{{ route('platform.accounts.enable', $account) }}">
                        @csrf
                        <button type="submit" class="btn btn-secondary"><x-icon name="check-circle" />Enable the account</button>
                    </form>
                @endif
                @if ($account->hasTwoStep())
                    <p class="muted">Lost phone and no recovery codes: turn two-step verification off. If their level needs it, they set it up again at the next sign-in.</p>
                    <form method="post" action="{{ route('platform.accounts.reset-two-step', $account) }}">
                        @csrf
                        <button type="submit" class="btn btn-ghost"><x-icon name="phone" />Reset two-step verification</button>
                    </form>
                @endif
            </section>
        @endunless
    </div>

    <section class="card stack" aria-labelledby="timeline">
        <div class="card-head">
            <h2 id="timeline">Recent activity</h2>
            <a class="btn btn-sm btn-ghost" href="{{ route('platform.activity', ['person' => $account->id]) }}">All<span class="visually-hidden"> activity of {{ $account->name }}</span><x-icon name="arrow-right" /></a>
        </div>
        @if ($activity->isEmpty())
            <p class="muted">Nothing recorded yet.</p>
        @else
            <ul class="list">
                @foreach ($activity as $entry)
                    <li><x-activity-entry :entry="$entry" :company="true" :details="true" /></li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
