{{--
    Provider fields, shared by "Add provider" and "Edit provider". $provider holds the values
    (a preset on a new one). The key field is write-only: it is never filled from the database.
--}}
@php
    $kind = old('kind', $provider?->kind ?? 'openai_compatible');
    $option = fn ($name, $default = '') => old($name, $provider?->option($name, $default) ?? $default);
    $editing = $provider?->exists ?? false;
@endphp
<fieldset class="form-section">
    <legend>Provider</legend>
    <div class="form-row">
        <x-field name="name" label="Name" :value="$provider?->name" :required="true" maxlength="64" autocomplete="off"
            hint="Shown on the routing and usage screens." />
        <div class="field">
            <label class="label" for="f-kind">Type</label>
            <select class="input" id="f-kind" name="kind" @error('kind') aria-invalid="true" @enderror>
                @foreach (\App\Ai\Providers::KINDS as $value => $label)
                    <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="hint">OpenAI-compatible covers OpenAI, DeepSeek and other services with the same request format.</p>
        </div>
    </div>
    <x-field name="base_url" label="Address" :value="$provider?->base_url" :required="true" maxlength="255" autocomplete="off" inputmode="url"
        hint="The API address from the provider's documentation, starting with https://." />
    <div class="field">
        <label class="label" for="f-api-key">API key @if ($editing)<span class="muted">(optional)</span>@endif</label>
        <input class="input" type="password" id="f-api-key" name="api_key" value="" maxlength="500" autocomplete="new-password" spellcheck="false"
            @unless ($editing) required @endunless @error('api_key') aria-invalid="true" @enderror aria-describedby="f-api-key-hint{{ $errors->has('api_key') ? ' f-api-key-error' : '' }}">
        <p class="hint" id="f-api-key-hint">
            @if ($editing && $provider->hasKey())
                A key ending in {{ $provider->key_hint }} is saved. Leave this empty to keep it. A new host in the address needs the key again.
            @else
                Stored encrypted. It is never shown again, here or anywhere else.
            @endif
        </p>
        @error('api_key')
            <p class="field-error" id="f-api-key-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </div>
</fieldset>

<fieldset class="form-section">
    <legend>Requests</legend>
    <p class="muted">For OpenAI-compatible services only: they name a few request fields differently. Anthropic ignores these.</p>
    <div class="form-row">
        <div class="field">
            <label class="label" for="f-limit-field">Output limit field</label>
            <select class="input" id="f-limit-field" name="limit_field">
                @foreach (\App\Ai\Providers::LIMIT_FIELDS as $value)
                    <option value="{{ $value }}" @selected($option('limit_field', 'max_tokens') === $value)>{{ $value }}</option>
                @endforeach
            </select>
            <p class="hint">OpenAI: max_completion_tokens. DeepSeek: max_tokens.</p>
        </div>
        <div class="field">
            <label class="label" for="f-effort-field">Effort field</label>
            <select class="input" id="f-effort-field" name="effort_field">
                <option value="reasoning_effort" @selected($option('effort_field') === 'reasoning_effort')>reasoning_effort</option>
                <option value="" @selected($option('effort_field') === '')>None (the service has no effort setting)</option>
            </select>
        </div>
    </div>
    <div class="form-row">
        <div class="field">
            <label class="label" for="f-json-mode">JSON mode</label>
            <select class="input" id="f-json-mode" name="json_mode">
                @foreach (\App\Ai\Providers::JSON_MODES as $value => $label)
                    <option value="{{ $value }}" @selected($option('json_mode') === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <p class="hint">Used when the service has one. Our own check of every answer runs either way.</p>
        </div>
        <x-field name="timeout" label="Time limit (seconds)" type="number" :value="$option('timeout', \App\Ai\Providers::DEFAULT_TIMEOUT)" :required="true" min="5" max="300"
            hint="How long to wait for one answer." />
    </div>
</fieldset>

<fieldset class="form-section">
    <legend>Data</legend>
    <div class="choice-list">
        <input type="hidden" name="internal_knowledge" value="0">
        <label class="choice">
            <input type="checkbox" name="internal_knowledge" value="1" @checked(old('internal_knowledge', $provider?->internal_knowledge ?? false))>
            <span class="row-main"><span class="row-title">May receive internal knowledge</span><span class="row-meta">Tasks that touch internal facts or staff input run only on providers with this on. Each company's policy decides; leave it off until it is signed.</span></span>
        </label>
        @if ($editing)
            <input type="hidden" name="active" value="0">
            <label class="choice">
                <input type="checkbox" name="active" value="1" @checked(old('active', $provider->active))>
                <span class="row-main"><span class="row-title">In use</span><span class="row-meta">Off stops every call to this provider. Its models and history are kept.</span></span>
            </label>
        @endif
    </div>
</fieldset>
