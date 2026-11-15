{{-- The weekly email on My profile (App\Knowledge\WeeklyEmails): on or off, the day, the hour and the time zone. --}}
@php
    $user = auth()->user();
    $zone = old('timezone', $weekly['zone']);
    $on = (bool) old('weekly_email', $user->weekly_email);
    $latest = $weekly['latest'];
    $fieldError = fn (string $name) => $errors->first($name);
@endphp
<section class="card stack" id="weekly" aria-labelledby="weekly-title">
    <h2 id="weekly-title">Weekly email</h2>
    <p class="muted">
        Once a week, when cards wait for you, an email says how many and about how long they take, with a link that signs you in once.
        @if ($weekly['receives'] === [])
            It starts once you review cards in a company.
        @else
            From: {{ implode(', ', $weekly['receives']) }}.
        @endif
    </p>
    @if (session('weekly_status'))
        <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('weekly_status') }}</span></p>
    @endif
    @if ($user->weekly_email && $weekly['receives'] !== [])
        <p>Next: <strong>{{ $weekly['next']->format('l j F, H:i') }}</strong> ({{ \App\Knowledge\WeeklyEmails::zoneLabel($weekly['zone']) }}), if cards wait for you then.</p>
    @endif
    @if ($latest)
        <p class="hint">Last one from {{ $company->name }}: {{ \App\Models\WeeklyEmail::STATUSES[$latest->status] ?? $latest->status }}, {{ ($latest->sent_at ?? $latest->created_at)->setTimezone($weekly['zone'])->format('j M Y, H:i') }}@if ($latest->status === 'sent') ({{ $latest->cards === 1 ? '1 card' : number_format($latest->cards).' cards' }})@endif.</p>
    @endif
    <form class="stack" method="post" action="{{ route('profile.weekly') }}" novalidate>
        @csrf
        @method('put')
        <div class="choice-list">
            <input type="hidden" name="weekly_email" value="0">
            <label class="choice">
                <input type="checkbox" name="weekly_email" value="1" @checked($on)>
                <span class="row-main"><span class="row-title">Send me the weekly email</span><span class="row-meta">Only when cards wait for you. Off: no email; your cards stay on Review.</span></span>
            </label>
        </div>
        <div class="form-row">
            <div class="field">
                <label class="label" for="f-weekly-day">Day</label>
                <select class="input" id="f-weekly-day" name="weekly_day" @if ($fieldError('weekly_day')) aria-invalid="true" aria-describedby="f-weekly-day-error" @endif>
                    @foreach (\App\Knowledge\WeeklyEmails::DAYS as $number => $day)
                        <option value="{{ $number }}" @selected((int) old('weekly_day', $user->weekly_day) === $number)>{{ $day }}</option>
                    @endforeach
                </select>
                @if ($fieldError('weekly_day'))<p class="field-error" id="f-weekly-day-error"><x-icon name="alert-circle" />{{ $fieldError('weekly_day') }}</p>@endif
            </div>
            <div class="field">
                <label class="label" for="f-weekly-hour">From</label>
                <select class="input" id="f-weekly-hour" name="weekly_hour" @if ($fieldError('weekly_hour')) aria-invalid="true" aria-describedby="f-weekly-hour-error" @endif>
                    @foreach (range(0, 23) as $hour)
                        <option value="{{ $hour }}" @selected((int) old('weekly_hour', $user->weekly_hour) === $hour)>{{ sprintf('%02d:00', $hour) }}</option>
                    @endforeach
                </select>
                @if ($fieldError('weekly_hour'))<p class="field-error" id="f-weekly-hour-error"><x-icon name="alert-circle" />{{ $fieldError('weekly_hour') }}</p>@endif
            </div>
        </div>
        <div class="field">
            <label class="label" for="f-timezone">Time zone</label>
            <select class="input" id="f-timezone" name="timezone" aria-describedby="f-timezone-hint{{ $fieldError('timezone') ? ' f-timezone-error' : '' }}" @if ($fieldError('timezone')) aria-invalid="true" @endif>
                @foreach (\App\Knowledge\WeeklyEmails::zones() as $region => $zones)
                    <optgroup label="{{ $region }}">
                        @foreach ($zones as $name)
                            <option value="{{ $name }}" @selected($zone === $name)>{{ \App\Knowledge\WeeklyEmails::zoneLabel($name) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <p class="hint" id="f-timezone-hint">Also where your week and month start in My numbers.@if ($user->timezone === null) Not chosen yet, so the platform's {{ \App\Knowledge\WeeklyEmails::zoneLabel($weekly['zone']) }} applies.@endif</p>
            @if ($fieldError('timezone'))<p class="field-error" id="f-timezone-error"><x-icon name="alert-circle" />{{ $fieldError('timezone') }}</p>@endif
        </div>
        <div class="form-actions"><button type="submit" class="btn btn-secondary"><x-icon name="check" />Save</button></div>
    </form>
</section>
