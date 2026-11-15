{{-- A test question's state, as a chip: its rating when rated, else how its answer stands. --}}
@php
    $rating = $rating ?? null;
    [$chipClass, $label] = match (true) {
        $rating === 'right' => ['chip-success', 'Right'],
        $rating === 'incomplete' => ['chip-warning', 'Incomplete'],
        $rating === 'wrong' => ['chip-danger', 'Wrong'],
        $status === 'done' => ['chip-info', 'Not rated yet'],
        $status === 'failed' => ['chip-danger', \App\Models\TestRun::STATUSES['failed']],
        $status === 'waiting' => ['chip-warning', \App\Models\TestRun::STATUSES['waiting']],
        default => ['chip-info', \App\Models\TestRun::STATUSES[$status] ?? (string) $status],
    };
@endphp
<span @class(['chip', $chipClass])>{{ $label }}</span>
