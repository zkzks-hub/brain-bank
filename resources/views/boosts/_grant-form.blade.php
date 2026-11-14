{{-- Grant a boost: for a request ($boost) or directly ($membership, or a person picker from $people).
     $models: only for the Super Admin; a CEO's boost keeps the person's model. --}}
@php
    $boost ??= null;
    $membership ??= null;
    $people ??= null;
    $prefix = 'g'.($boost?->id ?? 'new');
@endphp
<form class="stack" method="post" action="{{ $boost ? route('boosts.grant', $boost) : route('boosts.store') }}" novalidate>
    @csrf
    @if ($membership)
        <input type="hidden" name="membership_id" value="{{ $membership->id }}">
    @elseif ($people)
        <div class="field">
            <label class="label" for="{{ $prefix }}-person">Person</label>
            <select class="input" id="{{ $prefix }}-person" name="membership_id" required>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}" @selected((int) old('membership_id') === $person->id)>{{ $person->user->name }}@if ($person->department) · {{ $person->department->name }}@endif</option>
                @endforeach
            </select>
        </div>
    @endif
    <div class="form-row">
        <div class="field">
            <label class="label" for="{{ $prefix }}-task">For</label>
            <select class="input" id="{{ $prefix }}-task" name="task">
                <option value="">All their AI features</option>
                @foreach (\App\Ai\Tasks::personal() as $name => $task)
                    <option value="{{ $name }}" @selected(old('task', $boost?->task) === $name)>{{ $task['label'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="field">
            <label class="label" for="{{ $prefix }}-effort">Effort</label>
            <select class="input" id="{{ $prefix }}-effort" name="effort">
                @foreach (\App\Ai\Providers::EFFORT as $step => $label)
                    <option value="{{ $step }}" @selected(old('effort', $boost?->effort ?? 'deep') === $step)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
    </div>
    <div class="form-row">
        <div class="field">
            <label class="label" for="{{ $prefix }}-hours">Ends in</label>
            <select class="input" id="{{ $prefix }}-hours" name="hours">
                @foreach (\App\Models\AiBoost::DURATIONS as $hours => $label)
                    <option value="{{ $hours }}" @selected((int) old('hours', 8) === $hours)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        @php($error = $errors->first('cost_limit'))
        <div class="field">
            <label class="label" for="{{ $prefix }}-limit">Cost limit $</label>
            <input class="input" type="number" inputmode="decimal" step="0.01" min="0.01" max="1000" id="{{ $prefix }}-limit" name="cost_limit"
                value="{{ old('cost_limit', '2.00') }}" required @if ($error) aria-invalid="true" aria-describedby="{{ $prefix }}-limit-error" @endif>
            @if ($error)
                <p class="field-error" id="{{ $prefix }}-limit-error"><x-icon name="alert-circle" />{{ $error }}</p>
            @endif
        </div>
    </div>
    @if ($models->isNotEmpty())
        <div class="field">
            <label class="label" for="{{ $prefix }}-model">Model <span class="muted">(optional)</span></label>
            <select class="input" id="{{ $prefix }}-model" name="ai_model_id">
                <option value="">Their own model</option>
                @foreach ($models as $provider => $list)
                    <optgroup label="{{ $provider }}">
                        @foreach ($list as $model)
                            <option value="{{ $model->id }}" @selected((int) old('ai_model_id') === $model->id)>{{ $model->label }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
        </div>
    @endif
    @php($error = $errors->first('reason'))
    <div class="field">
        <label class="label" for="{{ $prefix }}-reason">Reason</label>
        <input class="input" type="text" id="{{ $prefix }}-reason" name="reason" maxlength="500" value="{{ old('reason') }}" required
            @if ($error) aria-invalid="true" aria-describedby="{{ $prefix }}-reason-error" @endif>
        @if ($error)
            <p class="field-error" id="{{ $prefix }}-reason-error"><x-icon name="alert-circle" />{{ $error }}</p>
        @endif
    </div>
    <div class="form-actions">
        <button type="submit" class="btn"><x-icon name="bolt" />{{ $boost ? 'Grant' : 'Grant a boost' }}</button>
    </div>
</form>
