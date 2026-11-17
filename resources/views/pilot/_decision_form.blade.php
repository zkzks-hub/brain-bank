{{-- The go / extend / no-go form. Needs $pilot, $choice and $changing. --}}
@php $decisionError = $errors->first('decision'); @endphp
<form class="stack" method="post" action="{{ route('pilot.decide', $pilot->id) }}" novalidate>
    @csrf
    <fieldset class="choice-list" aria-describedby="decision-hint{{ $decisionError ? ' decision-error' : '' }}">
        <legend class="label">{{ $changing ? 'New decision' : 'Decision' }}</legend>
        <p class="hint measure" id="decision-hint">For the next families of the company. It goes into the activity log with the reason, and the pilot's people are told.</p>
        @foreach (\App\Pilot\Decisions::DECISIONS as $key => [$label, $meaning])
            <label class="choice"><input type="radio" name="decision" value="{{ $key }}" required @checked($choice === $key) @if ($decisionError) aria-invalid="true" @endif><span><strong>{{ $label }}</strong>: {{ $meaning }}</span></label>
        @endforeach
        @if ($decisionError)
            <p class="field-error" id="decision-error"><x-icon name="alert-circle" />{{ $decisionError }}</p>
        @endif
    </fieldset>
    <x-field name="reason" label="Why" type="textarea" required :maxlength="\App\Pilot\Decisions::REASON_MAX"
        hint="In your words, with the numbers that decided it. {{ \App\Pilot\Decisions::REASON_MIN }} to {{ number_format(\App\Pilot\Decisions::REASON_MAX) }} characters." />
    <div class="form-actions">
        <button type="submit" class="btn btn-primary"><x-icon name="check" />{{ $changing ? 'Change the decision' : 'Save the decision' }}</button>
    </div>
</form>
