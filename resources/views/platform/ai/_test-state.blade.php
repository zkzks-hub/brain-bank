{{-- The result of a provider's last connection test, as a chip. --}}
@if ($provider->tested_at === null)
    <span class="muted">Not tested</span>
@elseif ($provider->test_ok)
    <span class="chip chip-success"><x-icon name="check-circle" />Connected {{ $provider->tested_at->diffForHumans() }}</span>
@else
    <span class="chip chip-danger"><x-icon name="alert-circle" />Failed {{ $provider->tested_at->diffForHumans() }}</span>
@endif
