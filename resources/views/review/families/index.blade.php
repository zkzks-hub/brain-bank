{{--
    Families (B3 list), phone first: every product family of the company with what waits for the
    person and its open gaps; each opens the family summary. A search box narrows the list.
--}}
@extends('shell')

@section('title', 'Families')

@section('content')
<a class="back-link" href="{{ route('review') }}"><x-icon name="arrow-left" />Review</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Families</h1>
        <p class="muted measure">See what {{ $company->name }} knows about each product family{{ $canAdd ? ', and add what you know' : '' }}{{ $canReview ? ', or review its cards' : '' }}.</p>
    </div>
</div>

<form class="card filters" method="get" action="{{ route('review.families') }}" role="search" aria-label="Find a family">
    <div class="field">
        <label class="label" for="f-find">Find a family</label>
        <input class="input" type="search" id="f-find" name="find" value="{{ $find }}" maxlength="{{ \App\Http\Controllers\Review\FamilyController::FIND_MAX }}">
    </div>
    <div class="cluster">
        <button type="submit" class="btn btn-secondary"><x-icon name="search" />Find</button>
        @if ($find !== '')
            <a class="btn btn-ghost" href="{{ route('review.families') }}">Show all</a>
        @endif
    </div>
</form>

@if ($families->isEmpty())
    <section class="card empty" aria-labelledby="none">
        <h2 id="none">{{ $find !== '' ? 'No family matches "'.$find.'"' : 'No families yet' }}</h2>
        <p class="muted measure">{{ $find !== '' ? 'Try fewer letters.' : 'Families appear here once the company\'s site has sent its products.' }}</p>
    </section>
@else
    <ul class="list card" role="list">
        @foreach ($families as $row)
            <li class="row">
                <div class="row-main">
                    <a class="row-title" href="{{ route('review.families.show', $row['family']) }}">{{ $row['family']->name }}</a>
                    <span class="row-meta">
                        @if ($canReview)
                            {{ $row['mine'] ? $row['mine'].' '.($row['mine'] === 1 ? 'card waits' : 'cards wait').' for you' : 'Nothing waits for you' }} ·
                        @endif
                        {{ $row['gaps'] ? $row['gaps'].' open '.($row['gaps'] === 1 ? 'gap' : 'gaps') : 'No open gaps' }}
                    </span>
                </div>
                <x-icon name="arrow-right" />
            </li>
        @endforeach
    </ul>
@endif
@endsection
