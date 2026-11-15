{{-- A source's state as a chip. --}}
@switch($source->status)
    @case('stored')
        <span class="chip chip-success"><x-icon name="check-circle" />Stored</span>
        @break
    @case('failed')
        <span class="chip chip-danger"><x-icon name="alert-circle" />Failed</span>
        @break
    @case('blocked')
        <span class="chip"><x-icon name="lock" />Not allowed</span>
        @break
    @default
        <span class="chip chip-info"><x-icon name="clock" />{{ $source->origin === 'site' ? 'Waiting for the site' : 'Waiting to fetch' }}</span>
@endswitch
