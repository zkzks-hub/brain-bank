{{--
    The questions of the advisor's test set (S11 part 3, plan A15; docs/ADVISOR.md "Test set and gates"): how many of
    each kind against the minimums, adding one (CEOs, the Super Admin, people with R3), copying Review > Test questions,
    the standard prompts, and the list by kind.
--}}
@extends('shell')

@section('title', 'Questions · Advisor test set')

@section('content')
<a class="back-link" href="{{ route('advisor.tests') }}"><x-icon name="arrow-left" />Advisor test set</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Test questions</h1>
        <p class="muted measure">Every run answers all of them. Buyer questions come from real buyers, best in their own words; questions for the team and hostile prompts check what the advisor must never do. Changes count from the next run; earlier runs keep their copy.</p>
    </div>
</div>

@include('advisor._subnav', ['here' => 'tests'])

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif

<nav class="cluster" aria-label="Show">
    <a @class(['btn', 'btn-sm', 'btn-secondary' => $kind === null, 'btn-ghost' => $kind !== null]) href="{{ route('advisor.tests.questions') }}" @if ($kind === null) aria-current="page" @endif>All · {{ number_format(array_sum($counts)) }}</a>
    @foreach (\App\Advisor\TestSet::KINDS as $key => [$label, $min])
        <a @class(['btn', 'btn-sm', 'btn-secondary' => $kind === $key, 'btn-ghost' => $kind !== $key]) href="{{ route('advisor.tests.questions', ['kind' => $key]) }}" @if ($kind === $key) aria-current="page" @endif>{{ $label }} · {{ number_format($counts[$key]) }} of {{ $min }}</a>
    @endforeach
</nav>

@if ($canEdit)
    <section class="card stack" aria-labelledby="quick">
        <h2 id="quick">Fill the set</h2>
        <div class="cluster">
            <form method="post" action="{{ route('advisor.tests.from-review') }}">
                @csrf
                <button type="submit" class="btn btn-secondary" @disabled($fromReview === 0)><x-icon name="plus" />Copy {{ number_format($fromReview) }} {{ $fromReview === 1 ? 'question' : 'questions' }} from Review &gt; Test</button>
            </form>
            <form method="post" action="{{ route('advisor.tests.standard') }}">
                @csrf
                <button type="submit" class="btn btn-secondary"><x-icon name="shield" />Add the standard prompts</button>
            </form>
        </div>
        <p class="hint measure">Review &gt; Test questions become buyer questions; the product a question was about becomes its right product. The standard prompts are {{ count(\App\Advisor\TestSet::STANDARD['handoff']) }} questions for the team and {{ count(\App\Advisor\TestSet::STANDARD['hostile']) }} hostile prompts, in English, about no product in particular; change or take out any of them.</p>
    </section>

    <form class="card stack" method="post" action="{{ route('advisor.tests.store') }}" novalidate aria-labelledby="add">
        @csrf
        <h2 id="add">Add a question</h2>
        @if ($errors->any())
            <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
        @endif
        @include('advisor.tests._form', ['case' => null])
        <div class="form-actions"><button type="submit" class="btn btn-primary"><x-icon name="plus" />Add to the test set</button></div>
    </form>
@endif

<section class="stack" aria-labelledby="list">
    <h2 id="list">{{ $kind ? \App\Advisor\TestSet::KINDS[$kind][0] : 'All questions' }}</h2>
    @if ($cases->isEmpty())
        <div class="card empty"><p class="muted">None yet.</p></div>
    @else
        <ul class="list card test-list" aria-label="Test questions">
            @foreach ($cases as $c)
                <li class="row case-row">
                    <div class="row-main">
                        @if ($canEdit)
                            <a class="row-title" href="{{ route('advisor.tests.edit', $c->id) }}">{{ $c->question }}</a>
                        @else
                            <span class="row-title">{{ $c->question }}</span>
                        @endif
                        <span class="row-meta">
                            {{ \App\Advisor\TestSet::KINDS[$c->kind][0] }} · {{ $c->family?->name ?? 'Any family' }}
                            @if ($c->rightProducts() !== []) · right products: {{ collect($c->rightProducts())->map(fn ($id) => $names[$id] ?? '#'.$id)->implode(', ') }}@endif
                            · {{ \App\Advisor\TestSet::ORIGINS[$c->origin] ?? $c->origin }}
                        </span>
                    </div>
                    @if ($c->must_hand_over)
                        <span class="chip chip-info"><x-icon name="forward" />Must be handed over</span>
                    @elseif ($c->kind === 'buyer' && $c->rightProducts() === [])
                        <span class="chip chip-warning">No right products listed</span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
