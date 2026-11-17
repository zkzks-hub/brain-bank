{{-- A pilot's state as a chip. $state: App\Models\Pilot::STATES key. --}}
@switch($state)
    @case('running')
        <span class="chip chip-info"><x-icon name="clock" />Running</span>
        @break
    @case('planned')
        <span class="chip chip-brass"><x-icon name="calendar" />Planned</span>
        @break
    @case('ended')
        <span class="chip chip-success"><x-icon name="check-circle" />Ended</span>
        @break
    @default
        <span class="chip"><x-icon name="x" />Cancelled</span>
@endswitch
