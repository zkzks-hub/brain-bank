{{-- Change or take out one question of the advisor's test set (S11 part 3; docs/ADVISOR.md "Test set and gates"). --}}
@extends('shell')

@section('title', 'Change a test question · Advisor test set')

@section('content')
<a class="back-link" href="{{ route('advisor.tests.questions', ['kind' => $case->kind]) }}"><x-icon name="arrow-left" />Test questions</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Change a test question</h1>
        <p class="muted measure">{{ \App\Advisor\TestSet::ORIGINS[$case->origin] ?? $case->origin }}, <time datetime="{{ $case->created_at->toIso8601String() }}">{{ $case->created_at->format('j M Y') }}</time>. Changes count from the next run.</p>
    </div>
</div>

<form class="card stack" method="post" action="{{ route('advisor.tests.update', $case->id) }}" novalidate>
    @csrf
    @method('put')
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    @include('advisor.tests._form')
    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><x-icon name="check" />Save</button>
        <a class="btn btn-ghost" href="{{ route('advisor.tests.questions', ['kind' => $case->kind]) }}">Cancel</a>
    </div>
</form>

<form class="card stack" method="post" action="{{ route('advisor.tests.destroy', $case->id) }}">
    @csrf
    @method('delete')
    <h2>Take it out</h2>
    <p class="muted measure">The next runs leave it out. Earlier runs keep their copy, so their gates do not change.</p>
    <div class="form-actions"><button type="submit" class="btn btn-secondary"><x-icon name="x" />Take out of the test set</button></div>
</form>
@endsection
