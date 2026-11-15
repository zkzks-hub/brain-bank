{{--
    The question form of Ask: a new conversation ($chat null) or a follow-up in $chat. The family is
    optional: Brain Bank finds it from the product codes and words of the question, or the
    conversation's last answer. $chosen: the family to start with.
--}}
@php
    $chat ??= null;
    $chosen ??= null;
    $label ??= $chat ? 'Ask a follow-up question' : 'Your question';
@endphp
<form class="card stack ask-form" method="post" action="{{ $chat ? route('ask.follow', $chat) : route('ask.store') }}" novalidate>
    @csrf
    <div class="field">
        <label class="label" for="f-question">{{ $label }}</label>
        <textarea class="input" id="f-question" name="question" rows="3" maxlength="{{ \App\Knowledge\Ask::QUESTION_MAX }}" aria-describedby="f-question-hint{{ $errors->has('question') ? ' f-question-error' : '' }}" @error('question') aria-invalid="true" @enderror>{{ old('question') }}</textarea>
        <p class="hint" id="f-question-hint">One question at a time, as you would ask a colleague. For example: "Does the MT-100 read on steel in the cold?" Up to {{ \App\Knowledge\Ask::QUESTION_MAX }} characters.</p>
        @error('question')
            <p class="field-error" id="f-question-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>
    @if ($families->isNotEmpty())
        <div class="field">
            <label class="label" for="f-family">Family <span class="muted">(optional)</span></label>
            <select class="input" id="f-family" name="family" aria-describedby="f-family-hint{{ $errors->has('family') ? ' f-family-error' : '' }}" @error('family') aria-invalid="true" @enderror>
                <option value="">Let Brain Bank find it</option>
                @foreach ($families as $f)
                    <option value="{{ $f->id }}" @selected((string) old('family', $chosen) === (string) $f->id)>{{ $f->name }}</option>
                @endforeach
            </select>
            <p class="hint" id="f-family-hint">Brain Bank finds the family from a product code or the family's name in your question, or keeps the one of your last answer.</p>
            @error('family')
                <p class="field-error" id="f-family-error"><x-icon name="alert-circle" />{{ $message }}</p>
            @enderror
        </div>
    @endif
    <div class="cluster">
        <button type="submit" class="btn"><x-icon name="chat" />Ask</button>
    </div>
</form>
