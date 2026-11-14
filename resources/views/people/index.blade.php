{{-- People in the current company (CEO desk People): level, department, status, two-step, last sign-in. --}}
@extends('shell')

@section('title', 'People')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>People</h1>
        <p class="muted measure">Everyone in {{ $company->name }}. Open a person to set their department and permissions, or to disable their access.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-secondary" href="{{ route('departments') }}"><x-icon name="drawers" />Departments</a>
        @if (auth()->user()->is_super_admin)
            <a class="btn" href="{{ route('platform.invitations.create', $company) }}"><x-icon name="plus" />Invite</a>
        @endif
    </div>
</div>

<section aria-labelledby="people-totals" class="tiles">
    <h2 id="people-totals" class="visually-hidden">People in numbers</h2>
    <div class="tile">
        <span class="tile-label"><x-icon name="users" />Active</span>
        <span class="stat-value">{{ $counts['active'] }}</span>
    </div>
    <div class="tile">
        <span class="tile-label"><x-icon name="pause" />Disabled</span>
        <span class="stat-value">{{ $counts['disabled'] }}</span>
    </div>
    @if ($counts['unplaced'])
        <a class="tile" href="{{ route('people', ['department' => 'none']) }}">
            <span class="tile-label"><x-icon name="alert-triangle" />No department</span>
            <span class="stat-value">{{ $counts['unplaced'] }}</span>
            <span class="stat-note">Members without one get no review cards</span>
        </a>
    @endif
</section>

<form class="card filters" method="get" action="{{ route('people') }}" role="search" aria-label="Find people">
    <div class="field field-wide">
        <label class="label" for="f-q">Name or email</label>
        <input class="input" type="search" id="f-q" name="q" value="{{ $filters['q'] }}" maxlength="100">
    </div>
    <div class="field">
        <label class="label" for="f-department">Department</label>
        <select class="input" id="f-department" name="department">
            <option value="">All</option>
            <option value="none" @selected($filters['department'] === 'none')>No department</option>
            @foreach ($departments as $department)
                <option value="{{ $department->id }}" @selected($filters['department'] === (string) $department->id)>{{ $department->name }}@if ($department->isRetired()) (retired)@endif</option>
            @endforeach
        </select>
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
        @if ($filters['q'] !== '' || $filters['department'] !== '' || $filters['status'])
            <a class="btn btn-ghost" href="{{ route('people') }}">Clear</a>
        @endif
    </div>
</form>

@if ($people->isEmpty())
    <section class="card empty">
        <h2>No one here</h2>
        <p class="muted measure">{{ $counts['active'] + $counts['disabled'] ? 'Nobody matches these filters.' : 'Nobody has joined '.$company->name.' yet. People join from an invitation.' }}</p>
    </section>
@else
    <div class="table-wrap">
        <table class="table">
            <caption class="visually-hidden">People in {{ $company->name }}</caption>
            <thead>
                <tr>
                    <th scope="col">Person</th>
                    <th scope="col">Level and department</th>
                    <th scope="col">Status</th>
                    <th scope="col">Last sign-in</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($people as $person)
                    <tr>
                        <td>
                            <span class="row-main">
                                <a href="{{ route('people.show', $person) }}">{{ $person->user->name }}</a>
                                <span class="row-meta">{{ $person->user->email }}</span>
                            </span>
                        </td>
                        <td>
                            <span class="cluster">
                                @if ($person->isCeo())
                                    <span class="chip chip-brass"><x-icon name="award" />CEO</span>
                                @elseif ($person->department)
                                    <span class="chip">{{ $person->department->name }}</span>
                                @else
                                    <span class="chip chip-warning"><x-icon name="alert-triangle" />No department</span>
                                @endif
                            </span>
                        </td>
                        <td>
                            @if (! $person->isActive())
                                <span class="chip chip-danger"><x-icon name="pause" />Disabled</span>
                            @elseif (! $person->user->isActive())
                                <span class="chip chip-danger"><x-icon name="lock" />Account disabled</span>
                            @else
                                <span class="chip chip-success"><x-icon name="check-circle" />Active</span>
                            @endif
                        </td>
                        <td class="nowrap">{{ $person->user->last_sign_in_at ? $person->user->last_sign_in_at->format('j M Y, H:i').' UTC' : 'Never' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
    {{ $people->links('pagination') }}
@endif
@endsection
