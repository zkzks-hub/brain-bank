{{--
    Notifications on My profile (App\Work\Notices; docs/WORK.md "Part 2"): how I am told by email (right
    away, a daily digest, a weekly digest, or only the bell) and which kinds reach me. Digests come at
    the day and hour of the weekly email, in my time zone; the Super Admin, who gets no weekly email,
    sets the day, hour and time zone here.
--}}
@php
    $user = auth()->user();
    $email = old('notify_email', $notify['email']);
    $on = old('notify', array_values(array_diff(array_keys($notify['types']), $notify['off'])));
    $hints = [
        'instant' => 'One email a minute at most, with everything new. Many emails on a busy day.',
        'daily' => 'One email a day, from your hour, only when something is new.',
        'weekly' => 'One email a week, on your day, from your hour.',
        'bell' => 'Nothing by email. Open the bell at the top of every screen.',
    ];
    $fieldError = fn (string $name) => $errors->first($name);
    $ownSchedule = $user->is_super_admin;
@endphp
<section class="card stack" id="notifications" aria-labelledby="notifications-title">
    <h2 id="notifications-title">Notifications</h2>
    <p class="muted">The bell at the top of every screen shows what concerns you. Each notification opens the exact task, statement or page. You are told by email {{ $notify['when'] }}.</p>
    @if (session('notify_status'))
        <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('notify_status') }}</span></p>
    @endif
    <form class="stack" method="post" action="{{ route('profile.notifications') }}" novalidate>
        @csrf
        @method('put')
        <fieldset class="choice-list" aria-describedby="f-notify-email-hint{{ $fieldError('notify_email') ? ' f-notify-email-error' : '' }}">
            <legend class="label">Email</legend>
            <p class="hint" id="f-notify-email-hint">Digests come {{ $ownSchedule ? 'at the day and hour below' : 'at the day and hour of your weekly email' }} ({{ \App\Knowledge\WeeklyEmails::zoneLabel($notify['zone']) }}).</p>
            @foreach (\App\Work\Notices::EMAIL as $key => $label)
                <label class="choice">
                    <input type="radio" name="notify_email" value="{{ $key }}" @checked($email === $key)>
                    <span class="row-main"><span class="row-title">{{ $label }}@if ($key === \App\Work\Notices::DEFAULT_EMAIL) <span class="chip">Default</span>@endif</span><span class="row-meta">{{ $hints[$key] }}</span></span>
                </label>
            @endforeach
            @if ($fieldError('notify_email'))<p class="field-error" id="f-notify-email-error"><x-icon name="alert-circle" />{{ $fieldError('notify_email') }}</p>@endif
        </fieldset>
        @if ($ownSchedule)
            <div class="form-row">
                <div class="field">
                    <label class="label" for="f-notify-day">Day of the weekly digest</label>
                    <select class="input" id="f-notify-day" name="weekly_day">
                        @foreach (\App\Knowledge\WeeklyEmails::DAYS as $number => $day)
                            <option value="{{ $number }}" @selected((int) old('weekly_day', $user->weekly_day) === $number)>{{ $day }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label class="label" for="f-notify-hour">From</label>
                    <select class="input" id="f-notify-hour" name="weekly_hour">
                        @foreach (range(0, 23) as $hour)
                            <option value="{{ $hour }}" @selected((int) old('weekly_hour', $user->weekly_hour) === $hour)>{{ sprintf('%02d:00', $hour) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
            <div class="field">
                <label class="label" for="f-notify-zone">Time zone</label>
                <select class="input" id="f-notify-zone" name="timezone" @if ($fieldError('timezone')) aria-invalid="true" aria-describedby="f-notify-zone-error" @endif>
                    @foreach (\App\Knowledge\WeeklyEmails::zones() as $region => $zones)
                        <optgroup label="{{ $region }}">
                            @foreach ($zones as $name)
                                <option value="{{ $name }}" @selected(old('timezone', $notify['zone']) === $name)>{{ \App\Knowledge\WeeklyEmails::zoneLabel($name) }}</option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </select>
                @if ($fieldError('timezone'))<p class="field-error" id="f-notify-zone-error"><x-icon name="alert-circle" />{{ $fieldError('timezone') }}</p>@endif
            </div>
        @endif
        @if ($notify['types'] !== [])
            <fieldset class="choice-list" aria-describedby="f-notify-kinds-hint">
                <legend class="label">Tell me about</legend>
                <p class="hint" id="f-notify-kinds-hint">Unticked kinds are neither on the bell nor in emails.</p>
                @foreach ($notify['types'] as $key => [$label, $who, $mailed])
                    <label class="choice choice-compact">
                        <input type="checkbox" name="notify[]" value="{{ $key }}" @checked(in_array($key, (array) $on, true))>
                        <span>{{ $label }}@unless ($mailed) <span class="hint">(bell only: it has its own alert email)</span>@endunless</span>
                    </label>
                @endforeach
                @if ($fieldError('notify'))<p class="field-error"><x-icon name="alert-circle" />{{ $fieldError('notify') }}</p>@endif
            </fieldset>
        @endif
        <div class="form-actions"><button type="submit" class="btn btn-secondary"><x-icon name="check" />Save</button></div>
    </form>
</section>
