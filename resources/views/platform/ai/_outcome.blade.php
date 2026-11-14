{{-- One ledger row's outcome as a chip. --}}
@php($label = \App\Models\AiCall::OUTCOMES[$outcome] ?? $outcome)
@switch($outcome)
    @case('ok')<span class="chip chip-success"><x-icon name="check-circle" />{{ $label }}</span>@break
    @case('error')@case('blocked')<span class="chip chip-danger"><x-icon name="alert-circle" />{{ $label }}</span>@break
    @default<span class="chip chip-warning"><x-icon name="alert-triangle" />{{ $label }}</span>
@endswitch
