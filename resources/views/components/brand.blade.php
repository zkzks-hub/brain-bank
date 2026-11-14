{{-- Brain Bank lockup: the mark (two stacked drawers forming a B, with brass pulls) and the product name from config. --}}
@props(['variant' => null, 'size' => null])
<span {{ $attributes->class(['brand', 'brand--on-panel' => $variant === 'panel', 'brand--lg' => $size === 'lg']) }}>
    <svg class="brand-mark" viewBox="0 0 48 48" aria-hidden="true" focusable="false">
        <rect class="mark-bg" width="48" height="48" rx="12"/>
        <path class="mark-drawer" d="M14 12h12.5a5.5 5.5 0 0 1 0 11H14z"/>
        <path class="mark-drawer" d="M14 25h15.5a5.5 5.5 0 0 1 0 11H14z"/>
        <rect class="mark-pull" x="18" y="16.6" width="7" height="1.8" rx=".9"/>
        <rect class="mark-pull" x="18" y="29.6" width="9" height="1.8" rx=".9"/>
    </svg>
    <span class="brand-name">{{ config('app.name') }}</span>
</span>
