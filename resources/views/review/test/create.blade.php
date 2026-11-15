{{--
    Test (B6), phone first: ask a customer question about a family, as a customer would ask it.
    Brain Bank answers in the background from what the company checked, with its sources; the
    person rates it. Below: the family's test questions with their verdicts (the test set).
    The Super Admin reads them; asking needs R3.
--}}
@extends('shell')

@section('title', 'Test the advisor')

@section('content')
<a class="back-link" href="{{ route('review.families.show', $family) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Test the advisor</h1>
        <p class="muted measure">Ask a question a customer really asked you about {{ $family->name }}. Brain Bank answers only from what your colleagues checked, and shows where each sentence comes from. Rate the answer: every question stays in the test set the advisor must pass before it goes live.</p>
    </div>
</div>

@if ($canTest)
    <form class="card stack" method="post" action="{{ route('review.test.store', $family) }}" novalidate>
        @csrf
        <div class="field">
            <label class="label" for="f-question">The customer's question</label>
            <textarea class="input" id="f-question" name="question" rows="4" maxlength="{{ \App\Knowledge\Testing::QUESTION_MAX }}" aria-describedby="f-question-hint{{ $errors->has('question') ? ' f-question-error' : '' }}" @error('question') aria-invalid="true" @enderror>{{ old('question') }}</textarea>
            <p class="hint" id="f-question-hint">In the customer's words, one question at a time. For example: "Will these tags read on a steel container outside in winter?" Up to {{ \App\Knowledge\Testing::QUESTION_MAX }} characters.</p>
            @error('question')
                <p class="field-error" id="f-question-error"><x-icon name="alert-circle" />{{ $message }}</p>
            @enderror
        </div>

        <div class="field">
            <label class="label" for="f-product">About which product <span class="muted">(optional)</span></label>
            <select class="input" id="f-product" name="product" @error('product') aria-invalid="true" aria-describedby="f-product-error" @enderror>
                <option value="">The whole family</option>
                @foreach ($products as $siteId => $item)
                    <option value="{{ $siteId }}" @selected((string) old('product', $product) === (string) $siteId)>{{ $item->title ?: '#'.$siteId }}{{ $item->sku ? ' · '.$item->sku : '' }}</option>
                @endforeach
            </select>
            @error('product')
                <p class="field-error" id="f-product-error"><x-icon name="alert-circle" />{{ $message }}</p>
            @enderror
        </div>

        <p class="alert alert-info"><x-icon name="lock" /><span>The answer may use staff-only knowledge, so it is read by the AI model {{ $company->name }} allows for internal knowledge and marks what the public advisor could not say. Nothing becomes public from here.</span></p>

        <div class="cluster">
            <button type="submit" class="btn"><x-icon name="chat" />Ask</button>
            <a class="btn btn-ghost" href="{{ route('review.families.show', $family) }}">Cancel</a>
        </div>
    </form>
@else
    <p class="alert alert-info"><x-icon name="info" /><span>Test questions come from {{ $company->name }}'s own people (the switch "Test the advisor", R3). You can read them and their answers.</span></p>
@endif

<section class="stack" aria-labelledby="set">
    <div class="stack-sm">
        <h2 id="set">Test questions about this family</h2>
        <p class="muted">
            @if ($counts['total'] === 0)
                None yet.
            @else
                {{ number_format($counts['total']) }} in the test set: {{ $counts['right'] }} right, {{ $counts['incomplete'] }} incomplete, {{ $counts['wrong'] }} wrong, {{ $counts['unrated'] }} not rated yet.
            @endif
        </p>
    </div>
    @if ($questions->isNotEmpty())
        <ul class="list card" role="list">
            @foreach ($questions as $q)
                <li class="row row-with-action">
                    <div class="row-main">
                        <a class="row-title" href="{{ route('review.tests.show', $q->id) }}">{{ $q->question }}</a>
                        <span class="row-meta">{{ $askers[$q->asked_by] ?? 'A former colleague' }} · <time datetime="{{ $q->created_at->toIso8601String() }}">{{ $q->created_at->format('j M Y') }}</time>{{ $q->runs > 1 ? ' · answered '.$q->runs.' times' : '' }}</span>
                    </div>
                    @include('review.test._state', ['status' => $q->lastRun?->status, 'rating' => $q->rating])
                </li>
            @endforeach
        </ul>
    @endif
</section>
@endsection
