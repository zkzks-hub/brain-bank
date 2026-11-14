{{-- Platform: every company with its contract standing. Super Admin only. --}}
@extends('shell')

@section('title', 'Companies')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Companies</h1>
        <p class="muted">Each company works in its own workspace. Access follows its contract.</p>
    </div>
    <a class="btn" href="{{ route('platform.companies.create') }}"><x-icon name="plus" />New company</a>
</div>

@if ($companies->isEmpty())
    <section class="card empty">
        <svg class="empty-art" viewBox="0 0 120 96" aria-hidden="true" focusable="false">
            <rect class="drawer" x="14" y="8" width="92" height="38" rx="8"/>
            <rect class="drawer" x="14" y="50" width="92" height="38" rx="8"/>
            <rect class="pull" x="48" y="25" width="24" height="4" rx="2"/>
            <rect class="pull pull-kept" x="48" y="67" width="24" height="4" rx="2"/>
        </svg>
        <h2>No companies yet</h2>
        <p class="muted measure">Add a company with its first contract. Its people can work once the contract is active.</p>
        <a class="btn" href="{{ route('platform.companies.create') }}"><x-icon name="plus" />Add the first company</a>
    </section>
@else
    <section aria-labelledby="totals" class="tiles tiles-4">
        <h2 id="totals" class="visually-hidden">Companies in numbers</h2>
        <div class="tile">
            <span class="tile-label"><x-icon name="building" />Companies</span>
            <span class="stat-value">{{ $totals['all'] }}</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="check-circle" />With access</span>
            <span class="stat-value">{{ $totals['running'] }}</span>
            <span class="stat-note">A contract covers today</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="clock" />Ending soon</span>
            <span class="stat-value">{{ $totals['ending'] }}</span>
            <span class="stat-note">Within {{ \App\Models\Subscription::ENDING_SOON_DAYS }} days</span>
        </div>
        <div class="tile">
            <span class="tile-label"><x-icon name="pause" />No access</span>
            <span class="stat-value">{{ $totals['paused'] }}</span>
            <span class="stat-note">Expired, suspended or not started</span>
        </div>
    </section>

    <div class="table-wrap">
        <table class="table">
            <caption class="visually-hidden">Companies and their contracts</caption>
            <thead>
                <tr>
                    <th scope="col">Company</th>
                    <th scope="col">Plan</th>
                    <th scope="col">Contract</th>
                    <th scope="col">Period</th>
                    <th scope="col" class="num">People</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($companies as $company)
                    @php([$state, $contract] = $standings[$company->id])
                    <tr>
                        <td><a href="{{ route('platform.companies.show', $company) }}">{{ $company->name }}</a></td>
                        <td>{{ $contract?->plan ?? '—' }}</td>
                        <td><x-contract-state :state="$state" :days="$contract?->daysLeft()" /></td>
                        <td class="nowrap">
                            @if ($contract)
                                {{ $contract->starts_on->format('j M Y') }} – {{ $contract->ends_on?->format('j M Y') ?? 'no end date' }}
                            @else
                                —
                            @endif
                        </td>
                        <td class="num">{{ $company->people_count }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
