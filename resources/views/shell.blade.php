{{--
    Application shell for signed-in pages.
    Wide screens: green side rail with the brand and navigation, top bar with the workspace and the account menu.
    Phones: top bar with the mark, the workspace and the account menu, and a tab bar at the bottom, in thumb reach.
    No scripts: the account menu is a <details> element.
    Pages pass $active (the navigation key), and may pass $workspace and $sample.
--}}
@extends('layout')

@section('body')
@php
    $user = auth()->user();
    $active ??= null;
    $sample ??= false;
    $workspace ??= $user->currentTenant()?->name ?? ($user->is_super_admin ? 'Platform' : null);
    // route => null: planned screen, not built yet. phone => shown in the tab bar.
    $navigation = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home', 'url' => url('/'), 'phone' => true],
        ['key' => 'review', 'label' => 'Review', 'icon' => 'cards', 'url' => $user->is_super_admin ? route('review') : null, 'phone' => true],
        ['key' => 'families', 'label' => 'Families', 'icon' => 'drawers', 'url' => null, 'phone' => true],
        ['key' => 'facts', 'label' => 'Facts', 'icon' => 'facts', 'url' => null, 'phone' => false],
        ['key' => 'activity', 'label' => 'Activity', 'icon' => 'activity', 'url' => null, 'phone' => true],
        ['key' => 'people', 'label' => 'People', 'icon' => 'users', 'url' => null, 'phone' => false],
    ];
@endphp
<div class="shell">
    <aside class="rail">
        <a class="brand-link" href="{{ url('/') }}"><x-brand variant="panel" /></a>
        <nav class="rail-nav" aria-label="Main">
            <ul>
                @foreach ($navigation as $item)
                    <li>
                        @if ($item['url'])
                            <a class="nav-item" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><x-icon :name="$item['icon']" />{{ $item['label'] }}</a>
                        @else
                            <span class="nav-item" aria-disabled="true"><x-icon :name="$item['icon']" />{{ $item['label'] }}<span class="nav-soon">Soon</span></span>
                        @endif
                    </li>
                @endforeach
            </ul>
        </nav>
    </aside>

    <div class="shell-main">
        <header class="topbar">
            <a class="brand-link topbar-brand" href="{{ url('/') }}"><x-brand /></a>
            @if ($workspace)
                <div class="workspace">
                    <span class="workspace-label">Workspace</span>
                    <span class="workspace-name">{{ $workspace }}@if ($sample) <span class="chip">Sample</span>@endif</span>
                </div>
            @endif
            <details class="menu account-menu">
                <summary class="menu-trigger">
                    <span class="avatar" aria-hidden="true">{{ $user->initials() }}</span>
                    <span class="menu-name">{{ $user->name }}</span>
                    <x-icon name="chevron-down" />
                </summary>
                <div class="menu-panel">
                    <div class="menu-head">
                        <strong>{{ $user->name }}</strong>
                        <span class="muted">{{ $user->email }}</span>
                        @if ($user->is_super_admin)
                            <span><span class="chip chip-brass"><x-icon name="award" />Super Admin</span></span>
                        @endif
                    </div>
                    @if ($user->is_super_admin)
                        <a class="menu-item" href="{{ route('design') }}"><x-icon name="gear" />Design system</a>
                    @endif
                    <form method="post" action="{{ route('sign-out') }}">
                        @csrf
                        <button type="submit" class="menu-item"><x-icon name="sign-out" />Sign out</button>
                    </form>
                </div>
            </details>
        </header>

        <main id="main" class="shell-content">
            @yield('content')
        </main>
    </div>

    <nav class="tabbar" aria-label="Main">
        <ul>
            @foreach (array_filter($navigation, fn ($item) => $item['phone']) as $item)
                <li>
                    @if ($item['url'])
                        <a class="tab" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><span class="tab-icon"><x-icon :name="$item['icon']" /></span>{{ $item['label'] }}</a>
                    @else
                        <span class="tab" aria-disabled="true"><span class="tab-icon"><x-icon :name="$item['icon']" /></span>{{ $item['label'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </nav>
</div>
@endsection
