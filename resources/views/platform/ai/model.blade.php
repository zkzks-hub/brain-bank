{{-- Platform: add or change a model of an AI provider: id, prices and the effort map. --}}
@extends('shell')

@php($editing = $model->exists)
@section('title', $editing ? 'Edit '.$model->label : 'Add model')

@section('content')
<a class="back-link" href="{{ route('platform.ai.show', $provider) }}"><x-icon name="arrow-left" />{{ $provider->name }}</a>
<div class="page-head">
    <h1>{{ $editing ? 'Edit model' : 'Add model' }}</h1>
</div>

<form class="card form-card" method="post" action="{{ $editing ? route('platform.ai.models.update', [$provider, $model]) : route('platform.ai.models.store', $provider) }}" novalidate>
    @csrf
    @if ($editing)
        @method('put')
    @endif
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    <fieldset class="form-section">
        <legend>Model</legend>
        <div class="form-row">
            <x-field name="model" label="Model id" :value="$model->model" :required="true" maxlength="128" autocomplete="off" spellcheck="false"
                hint="Exactly as the provider writes it. Test connection lists the ids your key can use." />
            <x-field name="label" label="Label" :value="$model->label" :required="true" maxlength="64" autocomplete="off" />
        </div>
        <x-field name="max_output_tokens" label="Output limit (tokens)" type="number" :value="$model->max_output_tokens" :required="true" min="1" max="1000000"
            hint="The most a task may ask this model to write in one answer." />
    </fieldset>
    <fieldset class="form-section">
        <legend>Prices</legend>
        <p class="muted">US dollars per million tokens, from the provider's price page. They change, so check them now and then.</p>
        <div class="form-row">
            <x-field name="input_price" label="Input" type="number" :value="$model->input_price" :required="true" min="0" step="0.0001" />
            <x-field name="output_price" label="Output" type="number" :value="$model->output_price" :required="true" min="0" step="0.0001" />
        </div>
        <x-field name="cached_input_price" label="Cached input" type="number" :value="$model->cached_input_price" min="0" step="0.0001"
            hint="When the provider prices repeated input lower. Empty means the input price." />
    </fieldset>
    <fieldset class="form-section">
        <legend>Effort</legend>
        <p class="muted">What each step of our scale means for this model: the provider's own effort value, sent as it is. Empty sends none.</p>
        <div class="form-row">
            @foreach (\App\Ai\Providers::EFFORT as $step => $label)
                @php($error = $errors->first('effort.'.$step))
                <div class="field">
                    <label class="label" for="f-effort-{{ $step }}">{{ $label }} <span class="muted">(optional)</span></label>
                    <input class="input" type="text" id="f-effort-{{ $step }}" name="effort[{{ $step }}]" value="{{ old('effort.'.$step, $model->effort[$step] ?? '') }}"
                        maxlength="32" autocomplete="off" spellcheck="false" @if ($error) aria-invalid="true" aria-describedby="f-effort-{{ $step }}-error" @endif>
                    @if ($error)
                        <p class="field-error" id="f-effort-{{ $step }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                    @endif
                </div>
            @endforeach
        </div>
    </fieldset>
    @if ($editing)
        <div class="choice-list">
            <input type="hidden" name="active" value="0">
            <label class="choice">
                <input type="checkbox" name="active" value="1" @checked(old('active', $model->active))>
                <span class="row-main"><span class="row-title">In use</span><span class="row-meta">Off removes it from routing. Its history is kept.</span></span>
            </label>
        </div>
    @endif
    <div class="form-actions">
        <button type="submit" class="btn">{{ $editing ? 'Save' : 'Add model' }}</button>
        <a class="btn btn-ghost" href="{{ route('platform.ai.show', $provider) }}">Cancel</a>
    </div>
</form>
@endsection
