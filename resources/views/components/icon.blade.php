{{-- Interface icons, drawn on a 24 px grid with a 2 px stroke. Decorative: the words next to them carry the meaning. --}}
@props(['name'])
<svg {{ $attributes->class(['icon']) }} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
@switch($name)
    @case('alert-circle')
        <circle cx="12" cy="12" r="9"/><path d="M12 7.5V13M12 16.5v.01"/>
        @break
    @case('globe')
        <circle cx="12" cy="12" r="9"/><path d="M3 12h18M12 3a13.5 13.5 0 0 1 0 18M12 3a13.5 13.5 0 0 0 0 18"/>
        @break
    @case('bell')
        <path d="M6 16.5V11a6 6 0 0 1 12 0v5.5l1.5 2H4.5z"/><path d="M10 20.5a2 2 0 0 0 4 0"/>
        @break
    @case('board')
        <rect x="3.5" y="4" width="17" height="12.5" rx="2"/><path d="m8 20.5 4-4 4 4M7.5 8.5h4M7.5 12h7"/>
        @break
    @case('tasks')
        <path d="M9 3.5h6V6H9z"/><path d="M15 4.75h3v15.75H6V4.75h3"/><path d="m9 13 2 2 4-4.5"/>
        @break
    @case('flag')
        <path d="M5.5 21V3.5"/><path d="M5.5 4.5h12l-2.5 4 2.5 4h-12"/>
        @break
    @case('compass')
        <circle cx="12" cy="12" r="9"/><path d="m15.5 8.5-2 5-5 2 2-5z"/>
        @break
    @case('chat')
        <path d="M4.5 5h15v10.5H10L5.5 19.5v-4h-1z"/><path d="M8.5 9h7M8.5 12h4.5"/>
        @break
    @case('alert-triangle')
        <path d="M12 3.5 2.5 20h19z"/><path d="M12 10v4.5M12 17.4v.01"/>
        @break
    @case('check-circle')
        <circle cx="12" cy="12" r="9"/><path d="m8 12.5 2.5 2.5L16 9.5"/>
        @break
    @case('help')
        <circle cx="12" cy="12" r="9"/><path d="M9.6 9.3a2.5 2.5 0 0 1 4.85.85c0 1.7-2.45 2.2-2.45 3.85M12 16.9v.01"/>
        @break
    @case('search')
        <circle cx="10.5" cy="10.5" r="6"/><path d="m15 15 5 5"/>
        @break
    @case('book')
        <path d="M5 4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5z"/><path d="M5 19.5A1.5 1.5 0 0 0 6.5 21H19v-3M9 7.5h6"/>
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
    {{-- Navigation --}}
    @case('home')
        <path d="M4 10.5 12 4l8 6.5V20a1 1 0 0 1-1 1h-4.5v-6h-5v6H5a1 1 0 0 1-1-1z"/>
        @break
    @case('cards')
        <rect x="4" y="7" width="13" height="13" rx="2"/><path d="M8 4h10a2 2 0 0 1 2 2v10"/>
        @break
    @case('drawers')
        <rect x="4" y="3.5" width="16" height="17" rx="2"/><path d="M4 12h16M10 7.75h4M10 16.25h4"/>
        @break
    @case('facts')
        <path d="M5 19.5V4.5A1.5 1.5 0 0 1 6.5 3H19v15H6.5A1.5 1.5 0 0 0 5 19.5 1.5 1.5 0 0 0 6.5 21H19v-3"/><path d="m9 10.5 2 2 4-4"/>
        @break
    @case('queue')
        <path d="M4 6h11M4 12h11M4 18h7"/><path d="m17 15 3 3-3 3"/>
        @break
    @case('gap')
        <circle cx="12" cy="12" r="8.5" stroke-dasharray="3.2 2.6"/><path d="M12 8.5v4M12 15.75v.01"/>
        @break
    @case('activity')
        <path d="M3 12h4l3-8 4 16 3-8h4"/>
        @break
    @case('users')
        <circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.2a6.5 6.5 0 0 1 3.5 5.8"/>
        @break
    @case('chevron-down')
        <path d="m6 9 6 6 6-6"/>
        @break
    @case('x')
        <path d="M6 6l12 12M18 6 6 18"/>
        @break
    {{-- Review decisions --}}
    @case('check')
        <path d="m5 12.5 4.5 4.5L19 7.5"/>
        @break
    @case('pencil')
        <path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13.5 6.5 4 4"/>
        @break
    @case('skip')
        <path d="m5 6 6 6-6 6M13 6l6 6-6 6"/>
        @break
    @case('forward')
        <path d="m14 5 6 6-6 6"/><path d="M20 11H10a6 6 0 0 0-6 6v2"/>
        @break
    @case('lock')
        <rect x="5" y="10.5" width="14" height="10" rx="2"/><path d="M8 10.5v-3a4 4 0 0 1 8 0v3"/>
        @break
    @case('sync')
        <path d="M20 11a8 8 0 0 0-14.3-4.9L4 8"/><path d="M4 4v4h4"/><path d="M4 13a8 8 0 0 0 14.3 4.9L20 16"/><path d="M20 20v-4h-4"/>
        @break
    @case('undo')
        <path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 0 11H11"/>
        @break
    {{-- Dashboard --}}
    @case('scale')
        <path d="M12 4v16M8 20h8M5 7h14"/><path d="m5 7-3 6.5a3 3 0 0 0 6 0zM19 7l-3 6.5a3 3 0 0 0 6 0z"/>
        @break
    @case('clock')
        <circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>
        @break
    @case('wallet')
        <rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18M16 15h2"/>
        @break
    @case('gear')
        <circle cx="12" cy="12" r="3"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3M5.3 5.3l2.1 2.1M16.6 16.6l2.1 2.1M5.3 18.7l2.1-2.1M16.6 7.4l2.1-2.1"/>
        @break
    {{-- Platform --}}
    @case('bolt')
        <path d="M13 3 5 13.5h6L10 21l8-10.5h-6z"/>
        @break
    @case('gauge')
        <path d="M3.5 17a8.5 8.5 0 1 1 17 0"/><path d="m12 17 4.5-6M3.5 17h17"/>
        @break
    @case('plug')
        <path d="M9 3v4M15 3v4M6.5 7h11v4a5.5 5.5 0 0 1-11 0zM12 16.5V21"/>
        @break
    @case('building')
        <path d="M4 21V5a1 1 0 0 1 1-1h9a1 1 0 0 1 1 1v16M15 9h4a1 1 0 0 1 1 1v11M2.5 21h19"/><path d="M8 8h3M8 12h3M8 16h3"/>
        @break
    @case('plus')
        <path d="M12 5v14M5 12h14"/>
        @break
    @case('calendar')
        <rect x="3.5" y="5" width="17" height="15.5" rx="2"/><path d="M3.5 10h17M8 3v4M16 3v4"/>
        @break
    @case('printer')
        <path d="M7 9V3.5h10V9"/><rect x="3.5" y="9" width="17" height="8" rx="2"/><path d="M7 14h10v6.5H7z"/>
        @break
    @case('download')
        <path d="M12 3.5v11M7.5 10l4.5 4.5 4.5-4.5"/><path d="M4.5 16v3.5h15V16"/>
        @break
    @case('arrow-left')
        <path d="M19 12H5M11 6l-6 6 6 6"/>
        @break
    @case('play')
        <circle cx="12" cy="12" r="9"/><path d="M10 8.5v7l5.5-3.5z"/>
        @break
    @case('pause')
        <circle cx="12" cy="12" r="9"/><path d="M10 9v6M14 9v6"/>
        @break
    {{-- Account security --}}
    @case('shield')
        <path d="M12 3 4.5 6v5.5c0 4.6 3.2 8.3 7.5 9.5 4.3-1.2 7.5-4.9 7.5-9.5V6z"/><path d="m9 12 2 2 4-4"/>
        @break
    @case('mail')
        <rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="m3.5 7 8.5 6 8.5-6"/>
        @break
    @case('sun')
        <circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M4.6 4.6l1.4 1.4M18 18l1.4 1.4M2.5 12h2M19.5 12h2M4.6 19.4 6 18M18 6l1.4-1.4"/>
        @break
    @case('moon')
        <path d="M19.5 14.5A8 8 0 0 1 9.5 4.5a8 8 0 1 0 10 10z"/>
        @break
    @case('device')
        <rect x="3" y="4.5" width="18" height="12" rx="1.5"/><path d="M8.5 20h7M12 16.5V20"/>
        @break
    @case('phone')
        <rect x="7" y="2.5" width="10" height="19" rx="2"/><path d="M11 18.5h2"/>
        @break
@endswitch
</svg>
