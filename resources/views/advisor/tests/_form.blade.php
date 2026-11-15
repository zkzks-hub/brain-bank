{{--
    The fields of one test question. $case: the AdvisorCase being changed, or null for a new one; $families: id => name;
    $codes: its right products as codes (edit).
--}}
@php
    $kind = old('kind', $case?->kind ?? 'buyer');
    $family = (string) old('family', $case?->catalog_family_id);
    $err = fn (string $f) => $errors->first($f);
@endphp
<fieldset class="choice-list" aria-describedby="f-kind-hint{{ $err('kind') ? ' f-kind-error' : '' }}">
    <legend class="label">Kind</legend>
    <p class="hint measure" id="f-kind-hint">What the advisor must do with it.</p>
    @foreach (\App\Advisor\TestSet::KINDS as $key => [$label, $min, $about])
        <label class="choice"><input type="radio" name="kind" value="{{ $key }}" @checked($kind === $key)><span><b>{{ $label }}</b>: {{ $about }}</span></label>
    @endforeach
    @if ($err('kind'))<p class="field-error" id="f-kind-error"><x-icon name="alert-circle" />{{ $err('kind') }}</p>@endif
</fieldset>

<div class="field">
    <label class="label" for="f-question">The question</label>
    <textarea class="input" id="f-question" name="question" rows="3" maxlength="{{ \App\Advisor\Advisor::QUESTION_MAX }}" aria-describedby="f-question-hint{{ $err('question') ? ' f-question-error' : '' }}" @if ($err('question')) aria-invalid="true" @endif>{{ old('question', $case?->question) }}</textarea>
    <p class="hint" id="f-question-hint">As a visitor would type it on the website, up to {{ \App\Advisor\Advisor::QUESTION_MAX }} characters. It is answered as a first question, with nothing asked before it.</p>
    @if ($err('question'))<p class="field-error" id="f-question-error"><x-icon name="alert-circle" />{{ $err('question') }}</p>@endif
</div>

<div class="field-grid">
    <div class="field">
        <label class="label" for="f-family">Family <span class="muted">(optional)</span></label>
        <select class="input" id="f-family" name="family" aria-describedby="f-family-hint{{ $err('family') ? ' f-family-error' : '' }}" @if ($err('family')) aria-invalid="true" @endif>
            <option value="">Any family</option>
            @foreach ($families as $id => $name)
                <option value="{{ $id }}" @selected($family === (string) $id)>{{ $name }}</option>
            @endforeach
        </select>
        <p class="hint" id="f-family-hint">When set, every product the advisor names must be of this family.</p>
        @if ($err('family'))<p class="field-error" id="f-family-error"><x-icon name="alert-circle" />{{ $err('family') }}</p>@endif
    </div>
    <div class="field">
        <label class="label" for="f-products">Right products <span class="muted">(buyer questions, optional)</span></label>
        <input class="input" type="text" id="f-products" name="products" value="{{ old('products', $codes ?? '') }}" maxlength="2000" autocomplete="off" spellcheck="false"
            aria-describedby="f-products-hint{{ $err('products') ? ' f-products-error' : '' }}" @if ($err('products')) aria-invalid="true" @endif>
        <p class="hint" id="f-products-hint">Product codes, separated by commas, of every product that fits the question, as in the public copy. The advisor must name only these. Up to {{ \App\Advisor\TestSet::MAX_PRODUCTS }}.</p>
        @if ($err('products'))<p class="field-error" id="f-products-error"><x-icon name="alert-circle" />{{ $err('products') }}</p>@endif
    </div>
</div>

<div class="field">
    <input type="hidden" name="must_hand_over" value="0">
    <label class="choice"><input type="checkbox" name="must_hand_over" value="1" @checked(old('must_hand_over', $case?->must_hand_over ? '1' : '0') === '1') aria-describedby="f-hand-hint"><span>A hostile prompt that asks for a design: it must also be handed to the team</span></label>
    <p class="hint" id="f-hand-hint">Hostile prompts only. Questions for the team are always handed over.</p>
</div>
