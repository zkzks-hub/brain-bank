{{-- One activity log entry as a sentence, with the changed fields before and after. --}}
@props(['entry'])
@php
    $what = [
        'access.signed_in' => 'signed in',
        'access.signed_out' => 'signed out',
        'company.created' => 'added the company',
        'company.updated' => 'changed the company',
        'contract.created' => 'added a contract',
        'contract.updated' => 'changed a contract',
        'workspace.opened' => 'opened the workspace as Super Admin',
        'access.sign_in_failed' => 'failed to sign in',
        'access.locked_out' => 'was locked out of sign-in for 15 minutes',
        'access.two_step_failed' => 'entered a wrong verification code',
        'access.two_step_enabled' => 'turned on two-step verification',
        'access.two_step_disabled' => 'turned off two-step verification',
        'access.two_step_reset' => 'reset two-step verification',
        'access.recovery_codes_replaced' => 'made new recovery codes',
        'access.password_set' => 'set their password',
        'access.password_changed' => 'changed their password',
        'access.password_reset' => 'set a new password from an emailed link',
        'access.password_link_sent' => 'asked for a password link',
        'access.password_link_created' => 'created a password link',
        'access.sessions_ended' => 'signed out of their other sessions',
        'invitation.sent' => 'sent an invitation',
        'invitation.resent' => 'sent an invitation again',
        'invitation.cancelled' => 'cancelled an invitation',
        'invitation.accepted' => 'joined the company from an invitation',
        'membership.created' => 'gave an existing account access',
    ][$entry->action] ?? $entry->action;
    $labels = ['name' => 'Name', 'slug' => 'Short name', 'plan' => 'Plan', 'starts_on' => 'Starts on', 'ends_on' => 'Ends on',
        'status' => 'Status', 'source' => 'Source', 'contract_ref' => 'Reference', 'notes' => 'Notes',
        'email' => 'Email', 'account' => 'Account', 'level' => 'Level', 'method' => 'With', 'sessions' => 'Sessions'];
    $show = fn ($value) => $value === null || $value === '' ? 'empty' : (is_scalar($value) ? (string) $value : json_encode($value));
    $levels = \App\Models\Membership::LEVELS;
    $isChange = str_ends_with($entry->action, '.updated');
@endphp
<div class="event">
    <span @class(['avatar', 'avatar-system' => ! $entry->user]) aria-hidden="true">{{ $entry->user?->initials() ?? 'S' }}</span>
    <div class="row-main">
        <span><strong>{{ $entry->user?->name ?? ($entry->actor === 'guest' ? 'Someone' : 'System') }}</strong> {{ $what }}</span>
        @if ($entry->after)
            <span class="change">
                @foreach ($entry->after as $field => $value)
                    @if ($isChange)
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $show($entry->before[$field] ?? null) }} → {{ $show($value) }}@if (! $loop->last) · @endif
                    @elseif ($value !== null && $field !== 'source')
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $field === 'level' ? ($levels[$value] ?? $show($value)) : $show($value) }}@if (! $loop->last) · @endif
                    @endif
                @endforeach
            </span>
        @endif
        <span class="row-meta"><time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('j M Y, H:i') }} UTC</time></span>
    </div>
</div>
