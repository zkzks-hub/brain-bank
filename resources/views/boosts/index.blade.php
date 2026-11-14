{{-- Boosts in this company (plan 8.7, CEO desk): requests to answer, live boosts, past ones, and a boost nobody asked for. --}}
@extends('shell')

@section('title', 'Boosts')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Boosts</h1>
        <p class="muted measure">More AI effort for one person, above their ceiling, for a while and up to a cost limit. Boosts draw on {{ $company->name }}'s monthly cap, not on the person's budget. Every boost is logged.</p>
    </div>
</div>

@error('boost')
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
@enderror

<div class="person-grid">
    <div class="stack-lg">
        <section class="card stack" aria-labelledby="asked">
            <h2 id="asked">Waiting for an answer @if ($requests->isNotEmpty())<span class="chip chip-warning">{{ $requests->count() }}</span>@endif</h2>
            @if ($requests->isEmpty())
                <p class="muted">No requests. People ask from their profile.</p>
            @else
                <ul class="list">
                    @foreach ($requests as $boost)
                        @include('boosts._row', ['boost' => $boost])
                        <li>
                            <details class="disclosure">
                                <summary>Answer {{ $boost->membership->user->name }}</summary>
                                <div class="stack">
                                    @include('boosts._grant-form', ['boost' => $boost, 'membership' => null, 'people' => null, 'models' => $models])
                                    <form class="cluster" method="post" action="{{ route('boosts.decline', $boost) }}">
                                        @csrf
                                        <label class="visually-hidden" for="d{{ $boost->id }}">Why not</label>
                                        <input class="input" type="text" id="d{{ $boost->id }}" name="reason" maxlength="500" placeholder="Why not (optional)">
                                        <button type="submit" class="btn btn-ghost"><x-icon name="x" />Decline</button>
                                    </form>
                                </div>
                            </details>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="card stack" aria-labelledby="live">
            <h2 id="live">Running now</h2>
            @if ($live->isEmpty())
                <p class="muted">No boost is running.</p>
            @else
                <ul class="list">
                    @foreach ($live as $boost)
                        @include('boosts._row', ['boost' => $boost, 'actions' => true])
                    @endforeach
                </ul>
            @endif
        </section>

        @if ($past->isNotEmpty())
            <section class="card stack" aria-labelledby="past">
                <h2 id="past">Earlier</h2>
                <ul class="list">
                    @foreach ($past as $boost)
                        @include('boosts._row', ['boost' => $boost])
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

    <section class="card stack" aria-labelledby="new">
        <h2 id="new">Boost someone</h2>
        @if ($people->isEmpty())
            <p class="muted">Nobody here you can boost.</p>
        @else
            @include('boosts._grant-form', ['boost' => null, 'membership' => null, 'people' => $people, 'models' => $models])
        @endif
    </section>
</div>
@endsection
