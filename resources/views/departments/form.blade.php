{{-- Add or edit a department: its name and starting permissions. Retire from here when nobody is in it. --}}
@extends('shell')

@php($editing = $department->exists)
@section('title', $editing ? $department->name : 'New department')

@section('content')
<a class="back-link" href="{{ route('departments') }}"><x-icon name="arrow-left" />Departments</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $editing ? $department->name : 'New department' }}</h1>
        <p class="muted measure">People who join this department start with these permissions. Each person's own set can be changed afterwards on their page.</p>
    </div>
</div>

<form class="card form-card" method="post" action="{{ $editing ? route('departments.update', $department) : route('departments.store') }}" novalidate>
    @csrf
    @if ($editing)
        @method('put')
    @endif
    <x-field name="name" label="Name" :value="$department->name" :required="true" maxlength="64" autocomplete="off" />
    <fieldset class="form-section">
        <legend>Starting permissions</legend>
        <x-switches :selected="$department->permissions ?? []" />
    </fieldset>
    <div class="form-actions">
        <button type="submit" class="btn"><x-icon name="check" />{{ $editing ? 'Save department' : 'Add department' }}</button>
        <a class="btn btn-ghost" href="{{ route('departments') }}">Cancel</a>
    </div>
</form>

@if ($editing && ! $department->platform_team)
    <section class="card stack" aria-labelledby="retire">
        <h2 id="retire">Retire this department</h2>
        @if ($peopleCount)
            <p class="muted">{{ $peopleCount }} {{ $peopleCount === 1 ? 'person is' : 'people are' }} in it. Move them to another department first.</p>
        @else
            <p class="muted">It leaves the lists for new people. Its history stays and you can bring it back.</p>
            <form method="post" action="{{ route('departments.retire', $department) }}">
                @csrf
                <button type="submit" class="btn btn-danger"><x-icon name="pause" />Retire {{ $department->name }}</button>
            </form>
        @endif
    </section>
@endif
@endsection
