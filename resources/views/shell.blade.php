{{--
    Application shell for signed-in pages.
    Wide screens: green side rail with the brand and navigation, top bar with the workspace and the account menu.
    Phones: top bar with the mark, the workspace and the account menu, and a tab bar at the bottom, in thumb reach.
    The tab bar has at most five working screens; the rest (Boosts) are in the account menu too.
    No scripts: the account menu is a <details> element.
    Pages pass $active (the navigation key), and may pass $workspace and $sample.
    $healthAlerts (view composer, Super Admin only): background work that stopped (App\Support\Health).
    $helpPage (view composer): the help page that explains this screen to this reader (App\Help\Manual).
    The workspace (company) comes from App\Tenancy\Workspace: a member with several companies, and the
    Super Admin, get a workspace menu to switch.
--}}
@extends('layout')

@section('body')
@php
    $user = auth()->user();
    $active ??= null;
    $sample ??= false;
    $current = \App\Tenancy\Workspace::current();
    $workspace ??= $current?->tenant?->name ?? ($user->is_super_admin ? 'Platform' : null);
    $switchable = ! $sample && ($user->is_super_admin || ($current && $current->others()->isNotEmpty()));
    // route => null: planned screen, not built yet ("Soon" in the side rail, never in the tab bar).
    // phone: true => in the tab bar; 'spare' => in the tab bar only while it has a free place.
    // Activity and People work inside a company; on the platform the Super Admin has its own versions below.
    $company = $sample ? null : $current?->tenant;
    $navigation = array_values(array_filter([
        ['key' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'home', 'url' => url('/'), 'phone' => true],
        // The review app: the people of the company who review cards (R1), add knowledge (R2) or test the advisor (R3), and the Super Admin inside a company (App\Knowledge\Review::canOpen).
        ! $sample && \App\Knowledge\Review::canOpen($user, $company)
            ? ['key' => 'review', 'label' => 'Review', 'icon' => 'cards', 'url' => route('review'), 'phone' => true] : null,
        // Ask (docs/ASK.md): the company's people with C1; CEOs and the Super Admin also open it for its setting.
        ! $sample && (\App\Knowledge\Ask::canUse($user, $company) || \App\Knowledge\Ask::canSetGeneral($user, $company))
            ? ['key' => 'ask', 'label' => 'Ask', 'icon' => 'chat', 'url' => route('ask'), 'phone' => 'spare'] : null,
        // Messages (docs/MESSAGES.md): the room and private messages, for the people who have them once the company switched them on, and for the CEOs and the Super Admin who switch them on. $unread: one capped count.
        ! $sample && \App\Chat\Messages::canOpen($user, $company)
            ? ['key' => 'messages', 'label' => 'Messages', 'icon' => 'messages', 'url' => route('messages'), 'phone' => 'spare', 'unread' => \App\Chat\Messages::unread($user, $company)] : null,
        // The knowledge desk (families, their sources, facts, the review queue, gaps): only for people who may open it (App\Knowledge\FactDesk::canSee).
        ...(! $company || \App\Knowledge\FactDesk::canSee($user, $company) ? [
            ['key' => 'families', 'label' => 'Families', 'icon' => 'drawers', 'url' => $company ? route('knowledge.families') : null, 'phone' => true],
            ['key' => 'facts', 'label' => 'Facts', 'icon' => 'facts', 'url' => $company ? route('knowledge.facts') : null, 'phone' => 'spare'],
            ['key' => 'queue', 'label' => 'Queue', 'icon' => 'queue', 'url' => $company ? route('knowledge.queue') : null, 'phone' => 'spare'],
            ['key' => 'gaps', 'label' => 'Gaps', 'icon' => 'gap', 'url' => $company ? route('knowledge.gaps') : null, 'phone' => 'spare'],
        ] : []),
        // Publishing (docs/PUBLISHING.md): the policy table and publish batches, for the Super Admin, CEOs and K3 to K5.
        ! $sample && \App\Publishing\Batches::canSee($user, $company)
            ? ['key' => 'publish', 'label' => 'Publish', 'icon' => 'globe', 'url' => route('publish'), 'phone' => 'spare'] : null,
        // The website advisor (docs/ADVISOR.md): its conversations and settings, for the Super Admin, CEOs and M3.
        ! $sample && \App\Advisor\Records::canSee($user, $company)
            ? ['key' => 'advisor', 'label' => 'Advisor', 'icon' => 'compass', 'url' => route('advisor'), 'phone' => 'spare'] : null,
        // Site sync (docs/SITE-SYNC.md): the change batches of the company's site, for the Super Admin, CEOs, W1 and W2.
        ! $sample && \App\Publishing\SiteSync::canSee($user, $company)
            ? ['key' => 'site-sync', 'label' => 'Site sync', 'icon' => 'sync', 'url' => route('site-sync'), 'phone' => 'spare'] : null,
        // Work routing (docs/WORK.md): the open board for people who review cards or add knowledge; the task desk for the Super Admin, CEOs and C4.
        ! $sample && \App\Work\Tasks::canBoard($user, $company)
            ? ['key' => 'board', 'label' => 'Board', 'icon' => 'board', 'url' => route('board'), 'phone' => $user->managesPeopleIn($company) ? 'spare' : true] : null,
        ! $sample && \App\Work\Tasks::canManage($user, $company)
            ? ['key' => 'tasks', 'label' => 'Tasks', 'icon' => 'tasks', 'url' => route('tasks'), 'phone' => 'spare'] : null,
        $company || ! $user->is_super_admin
            ? ['key' => 'activity', 'label' => 'Activity', 'icon' => 'activity', 'url' => $company ? route('activity') : null, 'phone' => true] : null,
        $user->managesPeopleIn($company)
            ? ['key' => 'people', 'label' => 'People', 'icon' => 'users', 'url' => route('people'), 'phone' => true] : null,
        $user->managesPeopleIn($company)
            ? ['key' => 'boosts', 'label' => 'Boosts', 'icon' => 'bolt', 'url' => route('boosts'), 'phone' => 'spare'] : null,
        // Points (docs/REWARDS.md): every line of the company for its CEOs and the Super Admin; members open theirs from My profile.
        $user->managesPeopleIn($company)
            ? ['key' => 'points', 'label' => 'Points', 'icon' => 'award', 'url' => route('points'), 'phone' => 'spare'] : null,
        // The pilot (docs/PILOT.md): a trial on one family and its results, for the company's CEOs and the Super Admin inside it.
        ! $sample && \App\Pilot\Pilots::canSee($user, $company)
            ? ['key' => 'pilot', 'label' => 'Pilot', 'icon' => 'flag', 'url' => route('pilot'), 'phone' => 'spare'] : null,
        // On phones Help is in the top bar, so the tab bar keeps its five places.
        ['key' => 'help', 'label' => 'Help', 'icon' => 'book', 'url' => route('help'), 'phone' => false],
    ]));
    // "Help for this screen" ($helpPage from the view composer): the page for this route, else the help home.
    // Not while two-step setup is required: every other address leads back to the setup.
    // The theme switch too: it saves to the account, which waits for the setup.
    // The tab bar: five places at most, only screens that work (quality review L7).
    // What does not fit is in the account menu ($menuNavigation), so phones reach every screen.
    $tabs = array_values(array_filter($navigation, fn ($item) => $item['url'] && $item['phone'] === true));
    $menuNavigation = [];
    foreach (array_filter($navigation, fn ($item) => $item['url'] && $item['phone'] === 'spare') as $item) {
        if (count($tabs) < 5) {
            $tabs[] = $item;
        }
        $menuNavigation[] = $item;
    }
    // Messages outside the tab bar (it is full): its unread count shows on the account picture on phones, where the menu holds it.
    $messagesItem = collect($navigation)->firstWhere('key', 'messages');
    $messagesInMenu = $messagesItem && ! collect($tabs)->contains('key', 'messages') ? $messagesItem : null;
    $helpPage ??= null;
    $showHelp = $user->hasTwoStep() || ! $user->requiresTwoStep();
    $platformNavigation = $user->is_super_admin ? [
        ['key' => 'companies', 'label' => 'Companies', 'icon' => 'building', 'url' => route('platform.companies')],
        ['key' => 'accounts', 'label' => 'Accounts', 'icon' => 'users', 'url' => route('platform.accounts')],
        ['key' => 'platform-activity', 'label' => 'Activity log', 'icon' => 'activity', 'url' => route('platform.activity')],
        ['key' => 'ai', 'label' => 'AI', 'icon' => 'plug', 'url' => route('platform.ai')],
    ] : [];
@endphp
<div class="shell">
    <aside class="rail">
        <a class="brand-link" href="{{ url('/') }}"><x-brand variant="panel" /></a>
        <nav class="rail-nav" aria-label="Main">
            <ul>
                @foreach ($navigation as $item)
                    <li>
                        @if ($item['url'])
                            <a class="nav-item" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><x-icon :name="$item['icon']" />{{ $item['label'] }}@include('messages._count', ['item' => $item, 'class' => 'nav-count'])</a>
                        @else
                            <span class="nav-item" aria-disabled="true"><x-icon :name="$item['icon']" />{{ $item['label'] }}<span class="nav-soon">Soon</span></span>
                        @endif
                    </li>
                @endforeach
            </ul>
            @if ($platformNavigation)
                <p class="rail-heading" id="rail-platform">Platform</p>
                <ul aria-labelledby="rail-platform">
                    @foreach ($platformNavigation as $item)
                        <li><a class="nav-item" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><x-icon :name="$item['icon']" />{{ $item['label'] }}</a></li>
                    @endforeach
                </ul>
            @endif
        </nav>
    </aside>

    <div class="shell-main">
        <header class="topbar">
            <a class="brand-link topbar-brand" href="{{ url('/') }}"><x-brand /></a>
            @if ($workspace && $switchable)
                <details class="menu workspace-menu">
                    <summary class="menu-trigger">
                        <span class="workspace">
                            <span class="workspace-label">Workspace</span>
                            <span class="workspace-name">{{ $workspace }}</span>
                        </span>
                        <x-icon name="chevron-down" />
                    </summary>
                    <div class="menu-panel">
                        @if ($user->is_super_admin)
                            @if ($current?->tenant)
                                <a class="menu-item" href="{{ route('platform.companies.show', $current->tenant) }}"><x-icon name="building" />Company details</a>
                                <form method="post" action="{{ route('workspace.switch') }}">
                                    @csrf
                                    <button type="submit" class="menu-item" name="company" value="platform"><x-icon name="arrow-left" />Back to the platform</button>
                                </form>
                            @endif
                            <a class="menu-item" href="{{ route('platform.companies') }}"><x-icon name="building" />All companies</a>
                        @else
                            <p class="menu-label">Switch to</p>
                            @foreach ($current->others() as $other)
                                <form method="post" action="{{ route('workspace.switch') }}">
                                    @csrf
                                    <button type="submit" class="menu-item" name="company" value="{{ $other->id }}"><x-icon name="building" />{{ $other->name }}</button>
                                </form>
                            @endforeach
                        @endif
                    </div>
                </details>
            @elseif ($workspace)
                <div class="workspace">
                    <span class="workspace-label">Workspace</span>
                    <span class="workspace-name">{{ $workspace }}@if ($sample) <span class="chip">Sample</span>@endif</span>
                </div>
            @endif
            @if ($showHelp && ! $sample)
                {{-- The bell (B9): unread notifications of every company, one indexed count (App\Work\Notices). --}}
                @php($unreadNotices = \App\Work\Notices::unread($user))
                @php($unreadLabel = $unreadNotices > \App\Work\Notices::COUNT_MAX ? \App\Work\Notices::COUNT_MAX.'+' : (string) $unreadNotices)
                <a class="topbar-bell" href="{{ route('notices') }}" @if ($active === 'notices') aria-current="page" @endif
                   aria-label="Notifications{{ $unreadNotices > 0 ? ', '.$unreadLabel.' unread' : '' }}" title="Notifications"><x-icon name="bell" />@if ($unreadNotices > 0)<span class="bell-count" aria-hidden="true">{{ $unreadLabel }}</span>@endif</a>
            @endif
            @if ($showHelp)
                <a class="topbar-help" href="{{ $helpPage ? route('help.show', $helpPage['name']) : route('help') }}"
                   @if ($helpPage) aria-label="Help for this screen: {{ $helpPage['title'] }}" title="Help for this screen: {{ $helpPage['title'] }}" @endif
                   @if ($active === 'help') aria-current="page" @endif><x-icon name="help" /><span>Help</span></a>
            @endif
            <details class="menu account-menu">
                <summary class="menu-trigger">
                    <span class="avatar" aria-hidden="true">{{ $user->initials() }}</span>
                    <span class="menu-name">{{ $user->name }}</span>
                    @if ($messagesInMenu)
                        @include('messages._count', ['item' => $messagesInMenu, 'class' => 'menu-count', 'words' => 'unread messages'])
                    @endif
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
                    <a class="menu-item" href="{{ route('profile') }}" @if ($active === 'profile') aria-current="page" @endif><x-icon name="award" />My profile</a>
                    <a class="menu-item" href="{{ route('account.security') }}" @if ($active === 'security') aria-current="page" @endif><x-icon name="shield" />Security</a>
                    @foreach ($menuNavigation as $item)
                        <a class="menu-item" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><x-icon :name="$item['icon']" />{{ $item['label'] }}@include('messages._count', ['item' => $item, 'class' => 'nav-count'])</a>
                    @endforeach
                    @if ($showHelp)
                        <a class="menu-item" href="{{ route('help') }}" @if ($active === 'help') aria-current="page" @endif><x-icon name="book" />Help</a>
                    @endif
                    @if ($user->is_super_admin)
                        <a class="menu-item" href="{{ route('platform.companies') }}"><x-icon name="building" />Companies</a>
                        <a class="menu-item" href="{{ route('platform.accounts') }}"><x-icon name="users" />Accounts</a>
                        <a class="menu-item" href="{{ route('platform.activity') }}"><x-icon name="activity" />Activity log</a>
                        <a class="menu-item" href="{{ route('platform.ai') }}"><x-icon name="plug" />AI</a>
                        <a class="menu-item" href="{{ route('design') }}"><x-icon name="gear" />Design system</a>
                    @endif
                    @if ($showHelp)
                        <x-theme-switch variant="menu" />
                    @endif
                    <form method="post" action="{{ route('sign-out') }}">
                        @csrf
                        <button type="submit" class="menu-item"><x-icon name="sign-out" />Sign out</button>
                    </form>
                </div>
            </details>
        </header>

        <main id="main" class="shell-content">
            @if ($healthAlerts ?? [])
                <div class="alert alert-error" role="status">
                    <x-icon name="alert-triangle" />
                    <span class="stack-xs">
                        <strong>Background work needs attention.</strong>
                        <span>{{ implode('. ', $healthAlerts) }}. Run <code>php artisan brainbank:check</code> over SSH to see why.</span>
                    </span>
                </div>
            @endif
            @if ($user->is_super_admin && $current?->tenant && ! $current->tenant->hasAccess())
                <p class="alert alert-warning"><x-icon name="alert-triangle" /><span><strong>{{ $current->tenant->name }} has no running contract.</strong> Its members cannot use the workspace. You see it as the Super Admin.</span></p>
            @endif
            @if (session('status'))
                <p class="alert alert-success" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
            @endif
            @if (session('warning'))
                <p class="alert alert-warning" role="status"><x-icon name="alert-triangle" /><span>{{ session('warning') }}</span></p>
            @endif
            @yield('content')
        </main>
    </div>

    <nav class="tabbar" aria-label="Main">
        <ul>
            @foreach ($tabs as $item)
                <li><a class="tab" href="{{ $item['url'] }}" @if ($active === $item['key']) aria-current="page" @endif><span class="tab-icon"><x-icon :name="$item['icon']" />@include('messages._count', ['item' => $item, 'class' => 'tab-count'])</span>{{ $item['label'] }}</a></li>
            @endforeach
        </ul>
    </nav>
</div>
@endsection
