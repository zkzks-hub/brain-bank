{{-- The AI section's own navigation: providers, task routing, the ledger. $tab names the current one. --}}
<nav class="subnav" aria-label="AI">
    <a href="{{ route('platform.ai') }}" @if ($tab === 'providers') aria-current="page" @endif><x-icon name="plug" />Providers</a>
    <a href="{{ route('platform.ai.tasks') }}" @if ($tab === 'tasks') aria-current="page" @endif><x-icon name="scale" />Task routing</a>
    <a href="{{ route('platform.ai.calls') }}" @if ($tab === 'calls') aria-current="page" @endif><x-icon name="wallet" />Calls and cost</a>
</nav>
