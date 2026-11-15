{{-- The state of a family's defect report as a chip. --}}
@if (! $family->current_export_id)
    <span class="chip"><x-icon name="clock" />No complete export</span>
@elseif ($family->reportIsCurrent())
    @if ($family->defects === 0)
        <span class="chip chip-success"><x-icon name="check-circle" />No defects</span>
    @else
        <span class="chip chip-warning"><x-icon name="alert-triangle" />{{ number_format($family->defects) }} {{ $family->defects === 1 ? 'defect' : 'defects' }}</span>
    @endif
@elseif ($family->check_status === 'failed')
    <span class="chip chip-danger"><x-icon name="alert-circle" />Check failed</span>
@elseif ($family->checkIsStuck())
    <span class="chip chip-warning"><x-icon name="alert-triangle" />Check seems stuck</span>
@elseif ($family->checkIsBusy())
    <span class="chip chip-info"><x-icon name="clock" />{{ \App\Models\CatalogFamily::CHECK_STATUSES[$family->check_status] }}</span>
@else
    <span class="chip"><x-icon name="pause" />Not checked</span>
@endif
