{{-- Departments of the current company (A3): people in each, starting permissions, retire and bring back. --}}
@extends('shell')

@section('title', 'Departments')

@section('content')
<a class="back-link" href="{{ route('people') }}"><x-icon name="arrow-left" />People</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Departments</h1>
        <p class="muted measure">A department decides which review cards reach its people and gives new people their starting permissions. Changing it later does not change the people already in it.</p>
    </div>
    <a class="btn" href="{{ route('departments.create') }}"><x-icon name="plus" />New department</a>
</div>

@error('department')
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
@enderror

<div class="table-wrap">
    <table class="table">
        <caption class="visually-hidden">Departments of {{ $company->name }}</caption>
        <thead>
            <tr>
                <th scope="col">Department</th>
                <th scope="col">Starting permissions</th>
                <th scope="col" class="num">People</th>
                <th scope="col"><span class="visually-hidden">Actions</span></th>
            </tr>
        </thead>
        <tbody>
            @foreach ($departments as $department)
                <tr>
                    <td>
                        <span class="cluster">
                            <strong>{{ $department->name }}</strong>
                            @if ($department->platform_team)
                                <span class="chip chip-info"><x-icon name="shield" />Platform team</span>
                            @endif
                            @if ($department->isRetired())
                                <span class="chip"><x-icon name="pause" />Retired</span>
                            @endif
                        </span>
                    </td>
                    <td>{{ $department->permissions ? implode(', ', $department->permissions) : 'None' }}</td>
                    <td class="num">
                        @if ($department->people_count)
                            <a href="{{ route('people', ['department' => $department->id]) }}">{{ $department->people_count }}<span class="visually-hidden"> people in {{ $department->name }}</span></a>
                        @else
                            0
                        @endif
                    </td>
                    <td class="num">
                        @if ($department->editableBy(auth()->user()))
                            <span class="cluster">
                                @if ($department->isRetired())
                                    <form method="post" action="{{ route('departments.restore', $department) }}">
                                        @csrf
                                        <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="undo" />Bring back<span class="visually-hidden"> {{ $department->name }}</span></button>
                                    </form>
                                @else
                                    <a class="btn btn-sm btn-ghost" href="{{ route('departments.edit', $department) }}"><x-icon name="pencil" />Edit<span class="visually-hidden"> {{ $department->name }}</span></a>
                                @endif
                            </span>
                        @else
                            <span class="muted">Super Admin</span>
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
<p class="hint">Switch codes: R review, T card topics, K knowledge desk, W website, M monitoring, C collaboration. Open a department to see each one in words.</p>
@endsection
