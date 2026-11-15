{{-- The state of a text a person added, as a chip. --}}
@php
    $chipClass = match ($status) {
        'sent' => 'chip-success',
        'ready', 'waiting' => 'chip-warning',
        'failed' => 'chip-danger',
        'queued', 'running' => 'chip-info',
        default => '',
    };
@endphp
<span @class(['chip', $chipClass])>{{ \App\Models\Addition::STATUSES[$status] ?? $status }}</span>
