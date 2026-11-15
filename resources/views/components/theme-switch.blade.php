{{--
    The theme switch: Light, Dark or System (App\Support\Theme). No scripts: one form, one
    button per choice; the chosen one is pressed (aria-pressed). The new theme shows on the next page.
    variant: menu (account menu), card (My profile), plain (signed-out screens).
--}}
@props(['variant' => 'plain'])
@php
    $theme = \App\Support\Theme::current();
    $icons = ['light' => 'sun', 'dark' => 'moon', 'system' => 'device'];
@endphp
<form {{ $attributes->class(['theme-switch', 'theme-switch-'.$variant]) }} method="post" action="{{ route('theme') }}">
    @csrf
    @method('PUT')
    <fieldset>
        <legend class="theme-switch-legend">Theme</legend>
        <div class="segmented">
            @foreach (\App\Support\Theme::CHOICES as $value => $label)
                <button type="submit" class="segment" name="theme" value="{{ $value }}" aria-pressed="{{ $theme === $value ? 'true' : 'false' }}"><x-icon :name="$icons[$value]" /><span class="segment-label">{{ $label }}</span></button>
            @endforeach
        </div>
    </fieldset>
</form>
