{{-- The state of one catalog export as a chip. --}}
@if ($export->status === 'complete')
    <span class="chip chip-success"><x-icon name="check-circle" />Complete</span>
@elseif ($export->status === 'failed')
    <span class="chip chip-danger"><x-icon name="alert-triangle" />Failed</span>
@else
    <span class="chip chip-warning"><x-icon name="clock" />Receiving {{ $export->chunks_received }} of {{ $export->chunks_expected }}</span>
@endif
