{{--
    The permission switches (system plan 5.4) as a checklist, one group per fieldset.
    Posts permissions[]. Old input wins after a failed submit. :readonly shows the
    held switches as a list instead of checkboxes.
--}}
@props(['selected' => [], 'readonly' => false])
@php
    $held = old('permissions', $errors->any() ? [] : $selected) ?? [];
    $held = is_array($held) ? $held : [];
@endphp
<div class="switch-groups">
    @foreach (\App\Access\Permissions::GROUPS as $key => [$label, $hint, $switches])
        @if ($readonly)
            @php($on = array_intersect_key($switches, array_flip($held)))
            <section class="stack-sm" aria-labelledby="sw-{{ $key }}">
                <h3 class="label" id="sw-{{ $key }}">{{ $label }}</h3>
                @if ($on)
                    <ul class="switch-list">
                        @foreach ($on as $code => $text)
                            <li><span class="switch-code">{{ $code }}</span>{{ $text }}</li>
                        @endforeach
                    </ul>
                @else
                    <p class="muted">None</p>
                @endif
            </section>
        @else
            <fieldset class="choice-list" @if ($hint) aria-describedby="sw-{{ $key }}-hint" @endif>
                <legend class="label">{{ $label }}</legend>
                @if ($hint)
                    <p class="hint" id="sw-{{ $key }}-hint">{{ $hint }}</p>
                @endif
                @foreach ($switches as $code => $text)
                    <label class="choice choice-compact">
                        <input type="checkbox" name="permissions[]" value="{{ $code }}" @checked(in_array($code, $held, true))>
                        <span class="switch-code">{{ $code }}</span>
                        <span>{{ $text }}</span>
                    </label>
                @endforeach
            </fieldset>
        @endif
    @endforeach
</div>
@error('permissions')
    <p class="field-error"><x-icon name="alert-circle" />{{ $message }}</p>
@enderror
