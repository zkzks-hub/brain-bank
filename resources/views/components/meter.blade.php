{{--
    A segmented bar drawn in SVG, so widths need no inline styles.
    parts: list of ['value' => int, 'label' => 'approved', 'class' => 'meter-a' | 'meter-b' | 'meter-c'].
    With nothing to show it draws one empty track.
--}}
@props(['parts', 'label' => null])
@php
    $width = 1000;
    $gap = 6;
    $shown = array_values(array_filter($parts, fn ($part) => $part['value'] > 0));
    $total = array_sum(array_column($shown, 'value'));
    $usable = $width - $gap * max(0, count($shown) - 1);
    $rects = [];
    $x = 0;
    foreach ($shown as $i => $part) {
        $w = $i === count($shown) - 1 ? $width - $x : round($usable * $part['value'] / $total, 1);
        $rects[] = ['class' => $part['class'], 'x' => $x, 'width' => $w];
        $x += $w + $gap;
    }
    if ($rects === []) {
        $rects[] = ['class' => 'meter-c', 'x' => 0, 'width' => $width];
    }
    $label ??= collect($parts)->map(fn ($part) => $part['value'].' '.$part['label'])->implode(', ');
@endphp
<svg {{ $attributes->class(['meter']) }} viewBox="0 0 {{ $width }} 10" preserveAspectRatio="none" role="img" aria-label="{{ $label }}">
@foreach ($rects as $rect)
    <rect class="{{ $rect['class'] }}" x="{{ $rect['x'] }}" width="{{ $rect['width'] }}" height="10"/>
@endforeach
</svg>
