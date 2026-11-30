{{-- Contract fields, shared by "New company" and the contract form. $contract may be null; $withStatus adds the status choice. --}}
@php
    $withStatus ??= true;
    $statusNow = old('status', $contract?->status ?? 'active');
@endphp
<div class="form-row">
    <x-field name="plan" label="Plan" :value="$contract?->plan" :required="true" list="plan-names" maxlength="64"
        hint="Pick one or type a new name." autocomplete="off" />
    <x-field name="contract_ref" label="Contract reference" :value="$contract?->contract_ref" maxlength="120"
        hint="Your number for the signed contract or invoice." autocomplete="off" />
</div>
<datalist id="plan-names">
    @foreach ($plans as $plan)
        <option value="{{ $plan }}"></option>
    @endforeach
</datalist>
<div class="form-row">
    <x-field name="starts_on" label="Starts on" type="date" :value="$contract?->starts_on?->format('Y-m-d')" :required="true" />
    <x-field name="ends_on" label="Ends on" type="date" :value="$contract?->ends_on?->format('Y-m-d')"
        hint="Last day of access. Leave empty for no end date." />
</div>
<div class="form-row">
    <x-field name="margin_percent" label="Margin (%)" type="number" :value="$contract?->margin_percent !== null ? \App\Billing\Pricing::plain((float) $contract->margin_percent) : null"
        min="{{ \App\Billing\Pricing::MIN_MARGIN }}" max="{{ \App\Billing\Pricing::MAX_MARGIN }}" step="0.01" inputmode="decimal"
        hint="Added on top of the cost of this contract's usage. Leave empty for the platform default ({{ \App\Billing\Pricing::label(\App\Billing\Pricing::platformMargin()) }}). Never shown to the company." />
</div>
@if ($withStatus)
    <fieldset class="choice-list" @error('status') aria-invalid="true" @enderror>
        <legend class="label">Status</legend>
        @foreach (['active' => ['Active', 'Members can work while the dates cover today.'],
                   'suspended' => ['Suspended', 'Paused now, for example an unpaid invoice. Data is kept.'],
                   'ended' => ['Ended', 'Closed for good. Use it to end a contract early.']] as $value => [$label, $help])
            <label class="choice">
                <input type="radio" name="status" value="{{ $value }}" @checked($statusNow === $value)>
                <span class="row-main"><span class="row-title">{{ $label }}</span><span class="row-meta">{{ $help }}</span></span>
            </label>
        @endforeach
        @error('status')
            <p class="field-error"><x-icon name="alert-circle" />{{ $message }}</p>
        @enderror
    </fieldset>
@endif
<x-field name="notes" label="Notes" type="textarea" :value="$contract?->notes" maxlength="2000"
    hint="Seen by the Super Admin only. Not copied into the activity log." />
