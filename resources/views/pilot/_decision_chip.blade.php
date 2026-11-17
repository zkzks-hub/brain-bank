{{-- A pilot's decision as a chip. $decision: App\Pilot\Decisions::DECISIONS key. --}}
@switch($decision)
    @case('go')
        <span class="chip chip-success"><x-icon name="check-circle" />Go</span>
        @break
    @case('no_go')
        <span class="chip chip-danger"><x-icon name="x" />No-go</span>
        @break
    @case('extend')
        <span class="chip chip-brass"><x-icon name="clock" />Extend</span>
        @break
@endswitch
