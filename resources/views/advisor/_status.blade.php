{{-- A message's status as a chip; a handoff reason after it. --}}
@php
    $chip = ['answered' => 'chip-success', 'partial' => 'chip-warning', 'not_answered' => 'chip-warning', 'handoff' => 'chip-info', 'failed' => 'chip-danger', 'running' => 'chip-info'][$message->status] ?? '';
    $icon = ['answered' => 'check-circle', 'partial' => 'gap', 'not_answered' => 'gap', 'handoff' => 'forward', 'failed' => 'alert-triangle', 'running' => 'clock'][$message->status] ?? 'info';
@endphp
<span class="chip {{ $chip }}"><x-icon :name="$icon" />{{ \App\Models\AdvisorMessage::STATUSES[$message->status] ?? $message->status }}</span>
@if ($message->handoff_reason && $message->status !== 'handoff')
    <span class="chip chip-info"><x-icon name="forward" />Colleague offered: {{ \App\Advisor\Advisor::HANDOFF_LABELS[$message->handoff_reason] ?? $message->handoff_reason }}</span>
@elseif ($message->handoff_reason)
    <span class="chip">{{ \App\Advisor\Advisor::HANDOFF_LABELS[$message->handoff_reason] ?? $message->handoff_reason }}</span>
@endif
@if ($message->rating)
    <span @class(['chip', 'chip-success' => $message->rating === 'up', 'chip-danger' => $message->rating === 'down'])><x-icon :name="$message->rating === 'up' ? 'check' : 'x'" />{{ \App\Models\AdvisorMessage::RATINGS[$message->rating] }}</span>
@endif
