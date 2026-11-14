{{-- The AI section's own navigation: providers, task routing, the ledger, usage, caps, per account. $tab names the current one.
     $capAlerts (view composer): caps at or past the alert line this month, shown on every AI screen. --}}
<nav class="subnav" aria-label="AI">
    <a href="{{ route('platform.ai') }}" @if ($tab === 'providers') aria-current="page" @endif><x-icon name="plug" />Providers</a>
    <a href="{{ route('platform.ai.tasks') }}" @if ($tab === 'tasks') aria-current="page" @endif><x-icon name="scale" />Task routing</a>
    <a href="{{ route('platform.ai.calls') }}" @if ($tab === 'calls') aria-current="page" @endif><x-icon name="clock" />Calls</a>
    <a href="{{ route('platform.ai.usage') }}" @if ($tab === 'usage') aria-current="page" @endif><x-icon name="wallet" />Usage and cost</a>
    <a href="{{ route('platform.ai.caps') }}" @if ($tab === 'caps') aria-current="page" @endif><x-icon name="gauge" />Caps</a>
    <a href="{{ route('platform.ai.accounts') }}" @if ($tab === 'accounts') aria-current="page" @endif><x-icon name="users" />Per account</a>
</nav>
@if ($capAlerts->isNotEmpty())
    @php($reached = $capAlerts->where('state', 'reached'))
    <div @class(['alert', 'alert-error' => $reached->isNotEmpty(), 'alert-warning' => $reached->isEmpty()]) role="status">
        <x-icon name="alert-triangle" />
        <span class="stack-xs">
            <strong>{{ $reached->isNotEmpty() ? 'A spending cap is reached.' : 'A spending cap is nearly used.' }}</strong>
            <span>
                @foreach ($capAlerts as $row)
                    {{ $row['name'] }}: ${{ number_format($row['spent'], 2) }} of ${{ number_format($row['limit'], 2) }} ({{ $row['percent'] }} %){{ $row['state'] === 'reached' ? ', new requests stopped' : '' }}{{ $loop->last ? '.' : ';' }}
                @endforeach
                @if ($tab !== 'caps')<a href="{{ route('platform.ai.caps') }}">See the caps</a>@endif
            </span>
        </span>
    </div>
@endif
