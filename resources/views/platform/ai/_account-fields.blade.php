{{-- The four AI settings of a person or a department (plan 8.7): model, default effort, ceiling, monthly budget.
     $holder: a Membership or a Department. $models: AccountAi::models() for its company. --}}
@php
    $steps = \App\Ai\Providers::EFFORT;
    $selects = [
        'ai_effort' => ['Default effort', 'Task default', 'Used when the person does not pick one. Empty: each task\'s own step.'],
        'ai_effort_ceiling' => ['Effort ceiling', 'No ceiling', 'The most they can pick. Only a boost goes above it.'],
    ];
@endphp
@php($error = $errors->first('ai_model_id'))
<div class="field">
    <label class="label" for="f-ai-model-id">Model <span class="muted">(optional)</span></label>
    <select class="input" id="f-ai-model-id" name="ai_model_id" aria-describedby="f-ai-model-id-hint{{ $error ? ' f-ai-model-id-error' : '' }}" @if ($error) aria-invalid="true" @endif>
        <option value="">Task routing</option>
        @foreach ($models as $provider => $list)
            <optgroup label="{{ $provider }}">
                @foreach ($list as $model)
                    <option value="{{ $model->id }}" @selected((int) old('ai_model_id', $holder->ai_model_id) === $model->id)>{{ $model->label }}</option>
                @endforeach
            </optgroup>
        @endforeach
    </select>
    <p class="hint" id="f-ai-model-id-hint">Tried first for their own AI features; the task's routing stays behind it. Only providers that may receive this company's internal knowledge are listed.</p>
    @if ($error)
        <p class="field-error" id="f-ai-model-id-error"><x-icon name="alert-circle" />{{ $error }}</p>
    @endif
</div>
<div class="form-row">
    @foreach ($selects as $field => [$label, $blank, $hint])
        @php($error = $errors->first($field))
        @php($id = 'f-'.str_replace('_', '-', $field))
        <div class="field">
            <label class="label" for="{{ $id }}">{{ $label }} <span class="muted">(optional)</span></label>
            <select class="input" id="{{ $id }}" name="{{ $field }}" aria-describedby="{{ $id }}-hint{{ $error ? ' '.$id.'-error' : '' }}" @if ($error) aria-invalid="true" @endif>
                <option value="">{{ $blank }}</option>
                @foreach ($steps as $step => $stepLabel)
                    <option value="{{ $step }}" @selected(old($field, $holder->{$field}) === $step)>{{ $stepLabel }}</option>
                @endforeach
            </select>
            <p class="hint" id="{{ $id }}-hint">{{ $hint }}</p>
            @if ($error)
                <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
            @endif
        </div>
    @endforeach
</div>
<x-field name="ai_monthly_usd" label="Monthly budget $" type="number" :value="$holder->ai_monthly_usd === null ? null : number_format((float) $holder->ai_monthly_usd, 2, '.', '')"
    step="0.01" min="0" max="100000" inputmode="decimal" hint="For their own AI features, each calendar month (UTC). Empty: no budget; the company's cap still applies." />
