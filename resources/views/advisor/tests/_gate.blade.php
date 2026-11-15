{{-- One gate of a scored run: passed or not, the share and the count, or what it still needs. $g: Gates::score()['gates'][key]. --}}
@php
    $share = $g['of'] > 0 ? (int) floor(100 * $g['ok'] / $g['of']).'%' : null;
@endphp
@if ($g['pass'])
    <span class="chip chip-success"><x-icon name="check-circle" />Passed</span>
@else
    <span class="chip chip-danger"><x-icon name="x" />Not passed</span>
@endif
<span class="row-meta">
    @if ($share !== null){{ $share }} · {{ number_format($g['ok']) }} of {{ number_format($g['of']) }}@else Nothing to judge @endif
    @if ($g['need']) · {{ $g['need'] }}@endif
</span>
