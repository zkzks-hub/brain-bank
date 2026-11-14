{{-- Interface icons, drawn on a 24 px grid with a 2 px stroke. Decorative: the words next to them carry the meaning. --}}
@props(['name'])
<svg {{ $attributes->class(['icon']) }} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
@switch($name)
    @case('alert-circle')
        <circle cx="12" cy="12" r="9"/><path d="M12 7.5V13M12 16.5v.01"/>
        @break
    @case('alert-triangle')
        <path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.4v.01"/>
        @break
    @case('check-circle')
        <circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>
        @break
    @case('info')
        <circle cx="12" cy="12" r="9"/><path d="M12 11v5.5M12 7.8v.01"/>
        @break
    @case('draft')
        <path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 12h6M9 16h4"/>
        @break
    @case('award')
        <circle cx="12" cy="9" r="5"/><path d="m8.6 12.7-1.6 8.3 5-2.6 5 2.6-1.6-8.3"/>
        @break
    @case('arrow-right')
        <path d="M5 12h14M13 6l6 6-6 6"/>
        @break
    @case('sign-out')
        <path d="M14 4h4a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-4M10 16l-4-4 4-4M6 12h10"/>
        @break
@endswitch
</svg>
