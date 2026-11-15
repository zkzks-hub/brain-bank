{{-- A run's state as a chip. $run: AdvisorTestRun. --}}
@if ($run->status === 'done')
    @if ($run->passed)
        <span class="chip chip-success"><x-icon name="check-circle" />Passed</span>
    @else
        <span class="chip chip-danger"><x-icon name="x" />Did not pass</span>
    @endif
@elseif ($run->busy())
    <span class="chip chip-info"><x-icon name="clock" />{{ \App\Models\AdvisorTestRun::STATUSES[$run->status] }} · {{ number_format($run->answered) }} of {{ number_format($run->cases) }}</span>
@else
    <span class="chip chip-warning"><x-icon name="pause" />{{ \App\Models\AdvisorTestRun::STATUSES[$run->status] ?? $run->status }}</span>
@endif
