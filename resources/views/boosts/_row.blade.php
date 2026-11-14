{{-- One boost as a list row: who, what, how long, how much, why; and End early when it is live and $actions is on. --}}
@php($actions ??= false)
@php($person ??= true)
<li class="row">
    <span class="row-main">
        <span class="row-title">
            @if ($person){{ $boost->membership->user->name }} · @endif{{ $boost->effortLabel() }} effort · {{ $boost->taskLabel() }}
        </span>
        <span class="row-meta">
            @if ($boost->status === 'requested')
                Asked {{ $boost->created_at->format('j M, H:i') }} UTC: “{{ $boost->request_reason }}”
            @else
                {{ $boost->statusLabel() }}@if ($boost->decider) by {{ $boost->decider->name }}@endif
                @if ($boost->expires_at && $boost->status === 'granted') · {{ $boost->isLive() ? 'until' : 'ended' }} {{ $boost->expires_at->format('j M, H:i') }} UTC @endif
                @if ($boost->cost_limit !== null) · ${{ number_format($boost->spent(), 2) }} of ${{ number_format((float) $boost->cost_limit, 2) }} @endif
                @if ($boost->aiModel) · {{ $boost->aiModel->label }} @endif
                @if ($boost->reason) · “{{ $boost->reason }}” @endif
            @endif
        </span>
    </span>
    @if ($actions && $boost->isLive())
        <form method="post" action="{{ route('boosts.revoke', $boost) }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="x" />End early<span class="visually-hidden"> the boost for {{ $boost->membership->user->name }}</span></button>
        </form>
    @endif
</li>
