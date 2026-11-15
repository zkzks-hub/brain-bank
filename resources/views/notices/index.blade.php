{{--
    Notifications (B9, system plan 13.5; docs/WORK.md "Part 2"): the bell's list, newest first, across the
    person's companies. Unread by default, or all. Each line opens its object through notices.open, which
    marks it read and opens its company first. No knowledge text: titles, the family, the company, when.
--}}
@extends('shell')

@section('title', 'Notifications')

@section('content')
@php
    $icons = ['task_mine' => 'tasks', 'task_news' => 'board', 'contribution' => 'check-circle', 'boost_answer' => 'bolt',
        'boost_request' => 'bolt', 'task_alert' => 'alert-triangle', 'weekly_summary' => 'activity', 'lockout' => 'shield',
        'ai_cap' => 'plug', 'job_failure' => 'alert-triangle'];
    $zone = \App\Knowledge\WeeklyEmails::timezone(auth()->user());
@endphp
<div class="page-head">
    <div class="stack-sm">
        <h1>Notifications</h1>
        <p class="muted measure">What happened that concerns you: tasks given to you, decisions on what you added{{ auth()->user()->is_super_admin || auth()->user()->memberships()->where('level', 'ceo')->exists() ? ', and what needs a manager' : '' }}. By email: {{ $when }}.</p>
    </div>
    <div class="page-head-actions">
        @if ($unread > 0)
            <form method="post" action="{{ route('notices.read') }}">
                @csrf
                <button type="submit" class="btn btn-secondary"><x-icon name="check" />Mark all as read</button>
            </form>
        @endif
        <a class="btn btn-ghost" href="{{ route('profile') }}#notifications"><x-icon name="gear" />Settings</a>
    </div>
</div>

<nav class="subnav subnav-wrap" aria-label="Show">
    <a href="{{ route('notices') }}" @if ($show === 'unread') aria-current="page" @endif>Unread{{ $unread > 0 ? ' ('.($unread > \App\Work\Notices::COUNT_MAX ? \App\Work\Notices::COUNT_MAX.'+' : $unread).')' : '' }}</a>
    <a href="{{ route('notices', ['show' => 'all']) }}" @if ($show === 'all') aria-current="page" @endif>All</a>
</nav>

@if ($notices->isEmpty())
    <div class="card empty">
        <p class="muted">{{ $show === 'unread' ? 'Nothing unread. You are up to date.' : 'No notifications yet. They come when something concerns you: a task given or forwarded to you, a decision on a statement you added, new work you can claim.' }}</p>
        @if ($show === 'unread')
            <p><a href="{{ route('notices', ['show' => 'all']) }}">See all notifications</a></p>
        @endif
    </div>
@else
    <ul class="fact-list notice-list" aria-label="{{ $show === 'unread' ? 'Unread notifications' : 'Notifications' }}">
        @foreach ($notices as $notice)
            <li class="card notice @if (! $notice->isRead()) notice-unread @endif">
                <span class="notice-icon" aria-hidden="true"><x-icon :name="$icons[$notice->type] ?? 'bell'" /></span>
                <span class="row-main">
                    <a class="row-title" href="{{ route('notices.open', $notice->id) }}">@if (! $notice->isRead())<span class="visually-hidden">Unread: </span>@endif{{ $notice->title }}</a>
                    @if ($notice->body)
                        <span class="row-meta">{{ $notice->body }}</span>
                    @endif
                    <span class="row-meta">
                        {{ $notice->tenant?->name ?? 'Platform' }} ·
                        <time datetime="{{ $notice->created_at->toIso8601String() }}" title="{{ $notice->created_at->setTimezone($zone)->format('j M Y, H:i') }}">{{ $notice->created_at->diffForHumans() }}</time>
                    </span>
                </span>
                @if (! $notice->isRead())
                    <span class="chip chip-brass notice-dot" aria-hidden="true">New</span>
                @endif
            </li>
        @endforeach
    </ul>
    @include('pagination', ['paginator' => $notices])
@endif
@endsection
