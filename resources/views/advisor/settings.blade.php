{{--
    The website advisor's settings (S11 part 1; docs/ADVISOR.md): on or off, and its limits. CEOs and the Super Admin.
--}}
@extends('shell')

@section('title', 'Settings · Website advisor')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Advisor settings</h1>
        <p class="muted measure">Whether the advisor answers visitors on {{ $company->name }}'s website, and how much it may do. Changes are in the activity log and count from the next question.</p>
    </div>
</div>

@include('advisor._subnav', ['here' => 'settings'])

@if (session('status'))
    <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif
@if ($errors->has('enabled'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('enabled') }}</span></p>
@elseif ($errors->any())
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the values marked below.</span></p>
@endif

@if ($settings === null)
    @include('advisor._unreachable')
@else
    <form class="card stack" method="post" action="{{ route('advisor.save') }}" novalidate>
        @csrf
        @method('put')
        @php $enabled = old('enabled', $settings['enabled'] ? '1' : '0') === '1'; @endphp
        <fieldset class="choice-list" aria-describedby="enabled-hint">
            <legend class="label">The advisor on the website</legend>
            <p class="hint measure" id="enabled-hint">Off until you switch it on. The site also needs the Brain Bank connector with the advisor turned on. When it is off, or a daily limit is reached, the site shows its contact form instead.</p>
            <label class="choice"><input type="radio" name="enabled" value="0" @checked(! $enabled)>Off: the site does not show the advisor</label>
            <label class="choice"><input type="radio" name="enabled" value="1" @checked($enabled)>On: visitors can ask about the products in the public copy</label>
        </fieldset>
        @if ($ready && ! $ready['ok'])
            <div class="alert alert-warning"><x-icon name="alert-triangle" /><div class="stack-sm">
                <p>Switching on needs a passing run of the <a href="{{ route('advisor.tests') }}">test set</a> on the setup visitors get:</p>
                <ul>
                    @foreach ($ready['problems'] as $problem)
                        <li>{{ $problem }}</li>
                    @endforeach
                </ul>
            </div></div>
            @if (auth()->user()->is_super_admin)
                <div class="field">
                    <label class="label" for="f-override-reason">Switch on anyway: your reason <span class="muted">(Super Admin, optional)</span></label>
                    <textarea class="input" id="f-override-reason" name="override_reason" rows="2" maxlength="500" aria-describedby="f-override-reason-hint{{ $errors->has('override_reason') ? ' f-override-reason-error' : '' }}" @error('override_reason') aria-invalid="true" @enderror>{{ old('override_reason') }}</textarea>
                    <p class="hint" id="f-override-reason-hint">Only to switch on without a passing run, for example a short pilot. At least {{ \App\Advisor\Gates::OVERRIDE_MIN }} characters; it goes into the activity log with the problems above.</p>
                    @error('override_reason')
                        <p class="field-error" id="f-override-reason-error"><x-icon name="alert-circle" />{{ $message }}</p>
                    @enderror
                </div>
            @endif
        @elseif ($ready && $ready['ok'])
            <p class="alert alert-success"><x-icon name="check-circle" /><span>The setup visitors get passed its latest test run, so the advisor can be switched on.</span></p>
        @endif
        @if (! $stats || (int) $stats->facts === 0)
            <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>Nothing is in the public copy yet. Switched on now, the advisor would answer every question with "the published product information does not cover that yet".</span></p>
        @endif

        <div class="field-grid">
            @foreach (\App\Advisor\Settings::LIMITS as $field => [$default, $min, $max, $label])
                <x-field :name="$field" :label="$label" type="number" :value="is_float($default) ? number_format((float) $settings[$field], 2, '.', '') : $settings[$field]" required
                    :hint="'From '.(is_float($default) ? '$'.number_format($min, 2) : $min).' to '.(is_float($default) ? '$'.number_format($max, 2) : number_format($max)).'. Default '.(is_float($default) ? '$'.number_format($default, 2) : $default).'.'"
                    :min="$min" :max="$max" :step="is_float($default) ? '0.01' : '1'" inputmode="{{ is_float($default) ? 'decimal' : 'numeric' }}" />
            @endforeach
        </div>
        <p class="hint measure">The spend limit adds up what each answer cost. The monthly AI caps on the platform still apply on top of it. Enquiries are kept {{ number_format(\App\Advisor\Advisor::LEAD_DAYS) }} days.</p>

        <div class="form-actions"><button type="submit" class="btn btn-primary"><x-icon name="check" />Save settings</button></div>
        @if ($settings['updated_at'])
            <p class="row-meta">Last changed <time datetime="{{ \Illuminate\Support\Carbon::parse($settings['updated_at'])->toIso8601String() }}">{{ \Illuminate\Support\Carbon::parse($settings['updated_at'])->format('j M Y, H:i') }}</time> UTC{{ $updatedBy ? ' by '.$updatedBy->name : '' }}.</p>
        @endif
    </form>
@endif
@endsection
