{{-- Platform: every account with its companies, status, two-step and last sign-in. Super Admin only. --}}
@extends('shell')

@section('title', 'Accounts')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Accounts</h1>
        <p class="muted measure">One account per person, across companies. Disable an account here to stop it everywhere; a company's CEO disables access to their company only.</p>
    </div>
</div>

@php($trustErrors = $errors->getBag('trust'))
<form class="card stack" method="post" action="{{ route('platform.trusted-browsers') }}" novalidate aria-labelledby="trust-title">
    @csrf
    @method('put')
    <div class="card-head">
        <h2 id="trust-title">Trusted browsers</h2>
        <span class="muted">{{ $trustedCount }} trusted now</span>
    </div>
    <p class="muted measure">After the two-step code, people can trust their browser: it then signs them in by itself, without the password or a code, for this many days. 0 turns it off and forgets every trusted browser. A shorter limit applies at once. A company can also turn it off on its page.</p>
    <div class="filters">
        <div class="field field-number">
            <label class="label" for="trust-days">Days a browser stays trusted</label>
            <input class="input" id="trust-days" name="days" type="number" inputmode="numeric" min="0" max="{{ \App\Auth\TrustedBrowsers::MAX_DAYS }}" step="1" required
                   value="{{ old('days', $trustDays) }}" aria-describedby="trust-days-hint @if ($trustErrors->has('days')) trust-days-error @endif" @if ($trustErrors->has('days')) aria-invalid="true" @endif>
            <p class="hint" id="trust-days-hint">0 to {{ \App\Auth\TrustedBrowsers::MAX_DAYS }}. Default {{ \App\Auth\TrustedBrowsers::DEFAULT_DAYS }}.</p>
            @if ($trustErrors->has('days'))
                <p class="field-error" id="trust-days-error"><x-icon name="alert-circle" />{{ $trustErrors->first('days') }}</p>
            @endif
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-secondary">Save</button></div>
    </div>
</form>

<form class="card filters" method="get" action="{{ route('platform.accounts') }}" role="search" aria-label="Find accounts">
    <div class="field field-wide">
        <label class="label" for="f-q">Name or email</label>
        <input class="input" type="search" id="f-q" name="q" value="{{ $filters['q'] }}" maxlength="100">
    </div>
    <div class="field">
        <label class="label" for="f-status">Status</label>
        <select class="input" id="f-status" name="status">
            <option value="">All</option>
            <option value="active" @selected($filters['status'] === 'active')>Active</option>
            <option value="disabled" @selected($filters['status'] === 'disabled')>Disabled</option>
        </select>
    </div>
    <div class="form-actions">
        <button type="submit" class="btn btn-secondary">Show</button>
        @if ($filters['q'] !== '' || $filters['status'])
            <a class="btn btn-ghost" href="{{ route('platform.accounts') }}">Clear</a>
        @endif
    </div>
</form>

@if ($accounts->isEmpty())
    <section class="card empty">
        <h2>No accounts match</h2>
    </section>
@else
    <div class="table-wrap">
        <table class="table">
            <caption class="visually-hidden">Accounts</caption>
            <thead>
                <tr>
                    <th scope="col">Account</th>
                    <th scope="col">Companies</th>
                    <th scope="col">Status</th>
                    <th scope="col">Two-step</th>
                    <th scope="col">Last sign-in</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($accounts as $account)
                    <tr>
                        <td>
                            <span class="row-main">
                                <a href="{{ route('platform.accounts.show', $account) }}">{{ $account->name }}</a>
                                <span class="row-meta">{{ $account->email }}</span>
                            </span>
                        </td>
                        <td>
                            @if ($account->is_super_admin)
                                <span class="chip chip-brass"><x-icon name="award" />Super Admin</span>
                            @else
                                <span class="cluster">
                                    @forelse ($account->memberships as $membership)
                                        <span @class(['chip', 'chip-danger' => ! $membership->isActive()])>{{ $membership->tenant->name }} · {{ $membership->levelLabel() }}</span>
                                    @empty
                                        <span class="muted">None</span>
                                    @endforelse
                                </span>
                            @endif
                        </td>
                        <td>
                            @if ($account->isActive())
                                <span class="chip chip-success"><x-icon name="check-circle" />Active</span>
                            @else
                                <span class="chip chip-danger"><x-icon name="lock" />Disabled</span>
                            @endif
                        </td>
                        <td>{{ $account->hasTwoStep() ? 'On' : 'Off' }}</td>
                        <td class="nowrap">{{ $account->last_sign_in_at ? $account->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Never' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $accounts->links('pagination') }}
@endif
@endsection
