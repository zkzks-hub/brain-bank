{{--
    Plan a pilot, or change an open one (S12, docs/PILOT.md). The family is chosen once; the first
    day can change only before it comes. CEOs and the Super Admin inside the company.
--}}
@extends('shell')

@section('title', $pilot ? 'Change the pilot' : 'Plan a pilot')

@section('content')
@php
    $days = (int) old('days', $pilot ? $pilot->days() : \App\Pilot\Pilots::DEFAULT_DAYS);
    $picked = array_map('intval', (array) old('people', $chosen));
@endphp
<div class="page-head">
    <div class="stack-sm">
        @if ($pilot)
            <a class="back-link" href="{{ route('pilot.show', $pilot->id) }}"><x-icon name="arrow-left" />{{ $pilot->title() }}</a>
        @else
            <a class="back-link" href="{{ route('pilot') }}"><x-icon name="arrow-left" />Pilot</a>
        @endif
        <h1>{{ $pilot ? 'Change the pilot' : 'Plan a pilot' }}</h1>
        <p class="muted measure">Days are {{ $company->name }}'s calendar days ({{ \App\Knowledge\WeeklyEmails::zoneLabel($zone) }}). Every change goes into the activity log.</p>
    </div>
</div>

@if ($errors->any())
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the values marked below.</span></p>
@endif

@if (! $pilot && $candidates->isEmpty())
    <div class="card empty stack-sm">
        <p><strong>Nobody can take part yet.</strong></p>
        <p class="muted measure">A pilot needs active members of {{ $company->name }} who may review cards (R1). Invite them or give them the switch on <a href="{{ route('people') }}">People</a>.</p>
    </div>
@elseif (! $pilot && $families->isEmpty())
    <div class="card empty stack-sm">
        <p><strong>No family yet.</strong></p>
        <p class="muted measure">Send the family from the company's site with the Brain Bank connector first. It then appears on <a href="{{ route('knowledge.families') }}">Families</a>.</p>
    </div>
@else
    <form class="card stack" method="post" action="{{ $pilot ? route('pilot.update', $pilot->id) : route('pilot.store') }}" novalidate>
        @csrf
        @if ($pilot) @method('put') @endif

        <section class="form-section stack" aria-labelledby="what">
            <h2 id="what" class="t-lg">What and when</h2>
            @if ($pilot)
                <div class="field">
                    <span class="label">Family</span>
                    <p>{{ $pilot->family?->name ?? 'Family '.$pilot->catalog_family_id }}</p>
                    <p class="hint">A pilot keeps its family. For another family, plan a new pilot after this one.</p>
                </div>
            @else
                <div class="field">
                    <label class="label" for="f-family">Family</label>
                    <select class="input" id="f-family" name="family" required aria-describedby="f-family-hint{{ $errors->has('family') ? ' f-family-error' : '' }}" @error('family') aria-invalid="true" @enderror>
                        <option value="">Choose a family</option>
                        @foreach ($families as $family)
                            <option value="{{ $family->id }}" @selected((int) old('family', $fromFamily) === $family->id)>{{ $family->name }}{{ $family->current_export_id ? '' : ' (no products sent yet)' }}</option>
                        @endforeach
                    </select>
                    <p class="hint" id="f-family-hint">The family whose cards the pilot's people review. The plan recommends one with clear specifications and few products to start.</p>
                    @error('family')
                        <p class="field-error" id="f-family-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
            @endif

            <div class="field-grid">
                @if ($startLocked)
                    <div class="field">
                        <span class="label">First day</span>
                        <p>{{ $pilot->starts_on->format('j M Y') }}</p>
                        <p class="hint">The pilot has started, so its first day stays.</p>
                    </div>
                @else
                    <x-field name="starts_on" label="First day" type="date" :value="$pilot?->starts_on->toDateString() ?? $today->toDateString()" required
                        :min="$today->toDateString()" :max="$today->addDays(\App\Pilot\Pilots::AHEAD_DAYS)->toDateString()"
                        hint="Today or a day in the next {{ \App\Pilot\Pilots::AHEAD_DAYS }} days." />
                @endif
                <x-field name="days" label="Length in days" type="number" :value="$days" required
                    :min="\App\Pilot\Pilots::MIN_DAYS" :max="\App\Pilot\Pilots::MAX_DAYS" step="1" inputmode="numeric"
                    hint="From {{ \App\Pilot\Pilots::MIN_DAYS }} to {{ \App\Pilot\Pilots::MAX_DAYS }} days. The plan's pilot is {{ \App\Pilot\Pilots::DEFAULT_DAYS }} days: two full weeks." />
            </div>
        </section>

        @php $peopleError = $errors->first('people') ?: $errors->first('people.*'); @endphp
        <fieldset class="choice-list form-section pilot-people" aria-describedby="people-hint{{ $peopleError ? ' people-error' : '' }}">
            <legend class="label">People</legend>
            <p class="hint measure" id="people-hint">One to {{ \App\Pilot\Pilots::MAX_PEOPLE }} people who may review cards. The plan asks 10 minutes a week of each. Only their decisions on this family count.</p>
            @foreach ($candidates as $person)
                <label class="choice"><input type="checkbox" name="people[]" value="{{ $person->id }}" @checked(in_array($person->id, $picked, true))>{{ $person->name }} <span class="muted">{{ $person->email }}</span></label>
            @endforeach
            @foreach ($picked as $id)
                @unless ($candidates->has($id))
                    <p class="hint">Someone chosen before can no longer review cards and is left out when you save.</p>
                    @break
                @endunless
            @endforeach
            @if ($peopleError)
                <p class="field-error" id="people-error"><x-icon name="alert-circle" />{{ $peopleError }}</p>
            @endif
        </fieldset>

        <section class="form-section stack" aria-labelledby="targets">
            <div class="stack-sm">
                <h2 id="targets" class="t-lg">Targets</h2>
                <p class="hint measure">What the pilot must show for the next families to follow. The starting values come from the plan; change them to what {{ $company->name }} agrees on. A rate is judged once {{ \App\Pilot\Targets::FEW_DECISIONS }} decisions are counted.</p>
            </div>
            <div class="field-grid">
                @foreach (\App\Pilot\Targets::DEFAULTS as $key => [$default, $min, $max, $label, $unit, $direction, $about])
                    @php $id = 'f-target-'.str_replace('_', '-', $key); $error = $errors->first('targets.'.$key); @endphp
                    <div class="field">
                        <label class="label" for="{{ $id }}">{{ $label }} <span class="muted">({{ $unit === '%' ? '%' : $unit }}, {{ $direction === 'at_least' ? 'at least' : 'at most' }})</span></label>
                        <input class="input" type="number" id="{{ $id }}" name="targets[{{ $key }}]" value="{{ old('targets.'.$key, $targets[$key]) }}" required
                            min="{{ $min }}" max="{{ $max }}" step="1" inputmode="numeric" aria-describedby="{{ $id }}-hint{{ $error ? ' '.$id.'-error' : '' }}" @if ($error) aria-invalid="true" @endif>
                        <p class="hint" id="{{ $id }}-hint">{{ $about }} From {{ $min }} to {{ $max }}; the plan's value is {{ $default }}.</p>
                        @if ($error)
                            <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>

        <x-field name="note" label="What the company wants to learn" type="textarea" :value="$pilot?->note" maxlength="500"
            hint="For example: whether the sales team can check the specifications of tags in a few minutes a week. Up to 500 characters." />

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><x-icon name="check" />{{ $pilot ? 'Save changes' : 'Plan the pilot' }}</button>
            <a class="btn btn-ghost" href="{{ $pilot ? route('pilot.show', $pilot->id) : route('pilot') }}">Cancel</a>
        </div>
    </form>
@endif
@endsection
