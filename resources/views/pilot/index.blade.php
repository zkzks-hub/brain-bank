{{--
    Pilots (S12, docs/PILOT.md): the company's pilots, newest first, and planning the next one.
    CEOs and the Super Admin inside the company.
--}}
@extends('shell')

@section('title', 'Pilot')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Pilot</h1>
        <p class="muted measure">Try the review work on one family with one or two people for about two weeks, then decide on facts whether the next families follow. Brain Bank counts the results as the pilot goes: time given, time on a card, how often the cards were right, and how much of the family got checked.</p>
    </div>
    @unless ($open)
        <div class="page-head-actions"><a class="btn btn-primary" href="{{ route('pilot.create') }}"><x-icon name="plus" />Plan a pilot</a></div>
    @endunless
</div>

@if ($open)
    <p class="alert alert-info"><x-icon name="info" /><span>{{ $open->state() === 'running' ? 'A pilot is running' : 'A pilot is planned' }}: <a href="{{ route('pilot.show', $open->id) }}">{{ $open->title() }}</a>. One pilot at a time; plan the next one when it ends.</span></p>
@endif

@if ($pilots->isEmpty())
    <div class="card empty stack-sm">
        <p><strong>No pilot yet.</strong></p>
        <p class="muted measure">Choose the family to try first and the people who review it. Brain Bank then shows what must be in place before the first day, and the results from the first decision on.</p>
    </div>
@else
    <ul class="list card" aria-label="Pilots, newest first">
        @foreach ($pilots as $p)
            <li class="row">
                <div class="row-main">
                    <a class="row-title" href="{{ route('pilot.show', $p->id) }}">{{ $p->title() }}</a>
                    <span class="row-meta">{{ number_format($p->people_count) }} {{ $p->people_count === 1 ? 'person' : 'people' }} · {{ number_format($p->days()) }} days</span>
                </div>
                @include('pilot._state', ['state' => $p->state()])
            </li>
        @endforeach
    </ul>
    {{ $pilots->links() }}
@endif
@endsection
