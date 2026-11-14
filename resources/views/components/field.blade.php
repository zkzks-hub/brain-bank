{{--
    A labelled form field with its hint and error, wired for screen readers.
    type: text | date | textarea. Old input wins over $value after a failed submit.
--}}
@props(['name', 'label', 'type' => 'text', 'value' => null, 'hint' => null, 'required' => false, 'list' => null, 'maxlength' => null])
@php
    $id = 'f-'.str_replace('_', '-', $name);
    $error = $errors->first($name);
    $describedBy = trim(($hint ? $id.'-hint ' : '').($error ? $id.'-error' : ''));
    $current = old($name, $value);
@endphp
<div class="field">
    <label class="label" for="{{ $id }}">{{ $label }}@unless ($required) <span class="muted">(optional)</span>@endunless</label>
    @if ($type === 'textarea')
        <textarea class="input" id="{{ $id }}" name="{{ $name }}" rows="3" @if ($maxlength) maxlength="{{ $maxlength }}" @endif @if ($error) aria-invalid="true" @endif @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif>{{ $current }}</textarea>
    @else
        <input class="input" type="{{ $type }}" id="{{ $id }}" name="{{ $name }}" value="{{ $current }}" @if ($required) required @endif @if ($list) list="{{ $list }}" @endif @if ($maxlength) maxlength="{{ $maxlength }}" @endif @if ($error) aria-invalid="true" @endif @if ($describedBy) aria-describedby="{{ $describedBy }}" @endif {{ $attributes }}>
    @endif
    @if ($hint)
        <p class="hint" id="{{ $id }}-hint">{{ $hint }}</p>
    @endif
    @if ($error)
        <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
    @endif
</div>
