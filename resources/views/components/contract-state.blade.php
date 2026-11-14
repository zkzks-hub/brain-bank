{{--
    The standing of a contract or a company as a chip: icon + word + colour.
    $state: active | ending | scheduled | expired | suspended | ended | none. $days: days left, for "ending".
--}}
@props(['state', 'days' => null])
@php
    [$class, $icon, $label] = match ($state) {
        'active' => ['chip-success', 'check-circle', 'Active'],
        'ending' => ['chip-warning', 'clock', $days === 1 ? 'Ends today' : "Ends in {$days} days"],
        'scheduled' => ['chip-info', 'calendar', 'Starts later'],
        'expired' => ['chip-danger', 'alert-circle', 'Expired'],
        'suspended' => ['chip-danger', 'pause', 'Suspended'],
        'ended' => ['', 'x', 'Ended'],
        default => ['', 'info', 'No contract'],
    };
@endphp
<span {{ $attributes->class(['chip', $class]) }}><x-icon :name="$icon" />{{ $label }}</span>
