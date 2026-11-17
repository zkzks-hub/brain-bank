{{-- A target's verdict as a chip. $verdict: App\Pilot\Targets::VERDICTS key. --}}
@switch($verdict)
    @case('met')
        <span class="chip chip-success"><x-icon name="check-circle" />Met</span>
        @break
    @case('missed')
        <span class="chip chip-danger"><x-icon name="x" />Missed</span>
        @break
    @case('open')
        <span class="chip chip-warning"><x-icon name="clock" />Not reached yet</span>
        @break
    @default
        <span class="chip"><x-icon name="info" />{{ \App\Pilot\Targets::VERDICTS[$verdict] ?? $verdict }}</span>
@endswitch
