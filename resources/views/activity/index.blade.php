{{--
    The activity log (A4): newest first, filters, pages by position (keyset), CSV export.
    Used inside a company (scoped by permission switches) and on the platform (Super Admin).
--}}
@extends('shell')

@section('title', $title)

@section('content')
@php
    $intro = match ($scope) {
        'platform' => 'Everything recorded on the platform and in every company. Entries are never changed or deleted.',
        'all' => 'Everything recorded in '.$company->name.', including what the Super Admin did here. Entries are never changed or deleted.',
        'department' => 'What the people in your department did in '.$company->name.'.',
        default => 'What you did in '.$company->name.'. Your actions carry your name.',
    };
    $exportQuery = $filter->query();
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $title }}</h1>
        <p class="muted measure">{{ $intro }}</p>
    </div>
    @php($summary = $scope === 'platform' || ($company && auth()->user()->managesPeopleIn($company)))
    @if ($canExport || $summary)
        <div class="page-head-actions">
            @if ($summary)
                <a class="btn btn-ghost" href="{{ route($route.'.summary') }}"><x-icon name="activity" />Weekly summary</a>
            @endif
            @if ($canExport)
                <a class="btn btn-secondary" href="{{ route($route.'.export', $exportQuery) }}"><x-icon name="draft" />Export CSV</a>
            @endif
        </div>
    @endif
</div>

<form class="card filters" method="get" action="{{ route($route) }}" aria-label="Filter the log">
    @if ($people->isNotEmpty())
        <div class="field field-wide">
            <label class="label" for="f-person">Person</label>
            <select class="input" id="f-person" name="person">
                <option value="">Everyone</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected($filter->person === $person->id)>{{ $person->name }}@if ($person->is_super_admin) (Super Admin)@endif</option>
                @endforeach
            </select>
        </div>
    @endif
    @if ($platform)
        <div class="field">
            <label class="label" for="f-company">Company</label>
            <select class="input" id="f-company" name="company">
                <option value="">All</option>
                <option value="platform" @selected($filter->company === 'platform')>Platform only</option>
                @foreach ($companies as $option)
                    <option value="{{ $option->id }}" @selected($filter->company === $option->id)>{{ $option->name }}</option>
                @endforeach
            </select>
        </div>
    @endif
    <div class="field">
        <label class="label" for="f-area">Area</label>
        <select class="input" id="f-area" name="area">
            <option value="">All</option>
            @foreach (\App\Activity\LogFilter::AREAS as $value => [$label])
                <option value="{{ $value }}" @selected($filter->area === $value)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="field">
        <label class="label" for="f-from">From</label>
        <input class="input" type="date" id="f-from" name="from" value="{{ $filter->from?->format('Y-m-d') }}">
    </div>
    <div class="field">
        <label class="label" for="f-to">To</label>
        <input class="input" type="date" id="f-to" name="to" value="{{ $filter->to?->format('Y-m-d') }}">
    </div>
    <div class="form-actions">
        <button type="submit" class="btn btn-secondary">Show</button>
        @if ($filter->any())
            <a class="btn btn-ghost" href="{{ route($route) }}">Clear</a>
        @endif
    </div>
</form>

<section class="card stack" aria-labelledby="entries">
    <h2 id="entries" class="visually-hidden">Entries</h2>
    @if ($entries->isEmpty())
        <p class="muted">{{ $filter->any() || $filter->before ? 'No entries match.' : 'Nothing recorded yet.' }}</p>
    @else
        <ul class="list">
            @foreach ($entries as $entry)
                <li><x-activity-entry :entry="$entry" :company="$platform" :details="$scope !== 'own'" /></li>
            @endforeach
        </ul>
    @endif
</section>

@if ($filter->before || $next)
    <nav class="pager" aria-label="Pages">
        @if ($filter->before)
            <a class="btn btn-ghost" href="{{ route($route, $filter->query()) }}"><x-icon name="arrow-left" />Newest</a>
        @else
            <span></span>
        @endif
        @if ($next)
            <a class="btn btn-ghost" href="{{ route($route, $filter->query() + ['before' => $next]) }}" rel="next">Older<x-icon name="arrow-right" /></a>
        @endif
    </nav>
@endif
<p class="hint">Times are in UTC.@if ($scope !== 'own') Network addresses are personal data: they are kept for security and shown to the people who can see this log.@endif</p>
@endsection
