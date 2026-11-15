{{-- The signed-out screens: the green brand panel on wide screens, one form card beside it. Children fill "form". --}}
@extends('layout')

@section('body')
<div class="auth">
    <aside class="auth-panel">
        <x-brand variant="panel" size="lg" />
        <svg class="auth-motif" viewBox="0 0 352 248" aria-hidden="true" focusable="false">
            @foreach ([0, 1, 2, 3] as $row)
                @foreach ([0, 1, 2] as $col)
                    @php($x = 2 + $col * 118)
                    @php($y = 2 + $row * 62)
                    @php($kept = $row === 1 && $col === 1)
                    <rect class="{{ $kept ? 'drawer-kept' : 'drawer' }}" x="{{ $x }}" y="{{ $y }}" width="108" height="52" rx="8"/>
                    <rect class="{{ $kept ? 'pull-kept' : 'pull' }}" x="{{ $x + 38 }}" y="{{ $y + 24 }}" width="32" height="4" rx="2"/>
                @endforeach
            @endforeach
        </svg>
        <div class="auth-panel-copy">
            <p class="auth-tagline">Your team's knowledge, checked and kept in one place.</p>
            <p class="auth-note">Every answer shows its source and who approved it.</p>
        </div>
    </aside>

    <main id="main" class="auth-main">
        <div class="auth-top"><x-brand /></div>
        @yield('form')
        <p class="auth-help"><a href="{{ ($helpPage ?? null) ? route('help.show', $helpPage['name']) : route('help') }}"><x-icon name="help" />{{ ($helpPage ?? null) ? 'Help: '.$helpPage['title'] : 'Help' }}</a></p>
        <x-theme-switch class="auth-theme" />
    </main>
</div>
@endsection
