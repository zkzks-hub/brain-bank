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
    ][$entry->action] ?? $entry->action;
    $labels = ['name' => 'Name', 'slug' => 'Short name', 'plan' => 'Plan', 'starts_on' => 'Starts on', 'ends_on' => 'Ends on',
        'status' => 'Status', 'source' => 'Source', 'contract_ref' => 'Reference', 'notes' => 'Notes'];
    $show = fn ($value) => $value === null || $value === '' ? 'empty' : (is_scalar($value) ? (string) $value : json_encode($value));
    $isChange = str_ends_with($entry->action, '.updated');
@endphp
<div class="event">
    <span @class(['avatar', 'avatar-system' => ! $entry->user]) aria-hidden="true">{{ $entry->user?->initials() ?? 'S' }}</span>
    <div class="row-main">
        <span><strong>{{ $entry->user?->name ?? 'System' }}</strong> {{ $what }}</span>
        @if ($entry->after)
            <span class="change">
                @foreach ($entry->after as $field => $value)
                    @if ($isChange)
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $show($entry->before[$field] ?? null) }} → {{ $show($value) }}@if (! $loop->last) · @endif
                    @elseif ($value !== null && $field !== 'source')
                        <b>{{ $labels[$field] ?? $field }}</b> {{ $show($value) }}@if (! $loop->last) · @endif
                    @endif
                @endforeach
            </span>
        @endif
        <span class="row-meta"><time datetime="{{ $entry->created_at->toIso8601String() }}">{{ $entry->created_at->format('j M Y, H:i') }} UTC</time></span>
    </div>
</div>
