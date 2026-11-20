{{--
    Add (B5), phone first: what a person knows about a family, in their own words. AI splits it into
    statements in the background; the person checks them before anything goes for review.
    Optional: one product of the family, one family question (sets the topic). Opened from a question a
    colleague sent from Ask ($asked), the text answers that question instead. Started from a comment in
    a discussion ($comment) or from a message in Messages ($fromMessage), the text starts as that.
    ($fromMessage and never $message: inside @error, $message is the error, and it is gone after it.)
--}}
@extends('shell')

@section('title', 'Add what you know')

@section('content')
@php($questions = \App\Knowledge\Questions::ALL)
<a class="back-link" href="{{ route('review.families.show', $family) }}"><x-icon name="arrow-left" />{{ $family->name }}</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>Add what you know</h1>
        <p class="muted measure">Write it as you would tell a colleague. Brain Bank splits it into short statements and shows them to you first; only the ones you keep go to a colleague for review.</p>
    </div>
</div>

<form class="card stack" method="post" action="{{ route('review.add.store', $family) }}" novalidate>
    @csrf
    @if ($comment)
        <input type="hidden" name="comment" value="{{ $comment->id }}">
        <p class="alert alert-info"><x-icon name="chat" /><span>This starts from your comment in a discussion. Change it as you like: once you send it, the discussion shows that it was added to the knowledge.</span></p>
    @endif
    @if ($fromMessage)
        <input type="hidden" name="message" value="{{ $fromMessage->id }}">
        <p class="alert alert-info"><x-icon name="messages" /><span>This starts from your message in Messages. Change it as you like: once you send it, the message shows that it was added to the knowledge.</span></p>
    @endif
    @if ($asked)
        <input type="hidden" name="asked" value="{{ $asked->id }}">
        <div class="alert alert-info"><x-icon name="chat" /><span>A colleague asked this in Ask: <strong class="asked-question">{{ $asked->question }}</strong> Once a statement of your text is found true, the question is answered and they hear it.</span></div>
    @else
    <div class="field">
        <label class="label" for="f-question">Which question does it answer <span class="muted">(optional)</span></label>
        <select class="input" id="f-question" name="question" @error('question') aria-invalid="true" aria-describedby="f-question-error" @enderror>
            <option value="">Anything about the family</option>
            @foreach ($questions as $key => [$topic, $text])
                <option value="{{ $key }}" @selected(old('question', $question) === $key)>{{ $text }}</option>
            @endforeach
        </select>
        @error('question')
            <p class="field-error" id="f-question-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>
    @endif

    <div class="field">
        <label class="label" for="f-product">Which product <span class="muted">(optional)</span></label>
        <select class="input" id="f-product" name="product" @error('product') aria-invalid="true" aria-describedby="f-product-error" @enderror>
            <option value="">The whole family, or several products</option>
            @foreach ($products as $siteId => $item)
                <option value="{{ $siteId }}" @selected((string) old('product', $product) === (string) $siteId)>{{ $item->title ?: '#'.$siteId }}{{ $item->sku ? ' · '.$item->sku : '' }}</option>
            @endforeach
        </select>
        @error('product')
            <p class="field-error" id="f-product-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>

    <div class="field">
        <label class="label" for="f-text">What you know</label>
        <textarea class="input" id="f-text" name="text" rows="9" maxlength="{{ \App\Knowledge\Adding::TEXT_MAX }}" aria-describedby="f-text-hint{{ $errors->has('text') ? ' f-text-error' : '' }}" @error('text') aria-invalid="true" @enderror>{{ old('text', $comment?->body ?? $fromMessage?->body) }}</textarea>
        <p class="hint" id="f-text-hint">Facts, tips and limits from your own work: where the products work, where they do not, what customers ask. Up to {{ number_format(\App\Knowledge\Adding::TEXT_MAX) }} characters. Leave out prices, a customer's settings and system designs: they are not collected.</p>
        @error('text')
            <p class="field-error" id="f-text-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>

    <p class="alert alert-info"><x-icon name="lock" /><span>Your text stays with {{ $company->name }}'s staff. It is read by the AI model your company allows for internal knowledge, it carries your name, and nothing of it becomes public from here.</span></p>

    <div class="cluster">
        <button type="submit" class="btn">Split into statements<x-icon name="arrow-right" /></button>
        <a class="btn btn-ghost" href="{{ route('review.families.show', $family) }}">Cancel</a>
    </div>
</form>
@endsection
