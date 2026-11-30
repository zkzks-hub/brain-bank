{{-- Family pipeline, step 4: reading the stored sources and the quote check (docs/KNOWLEDGE.md). --}}
@php
    $states = $reading['states'] ?? [];
    $left = ($states['queued'] ?? 0) + ($states['running'] ?? 0);
    $done = ($states['done'] ?? 0) + ($states['skipped'] ?? 0);
    $complete = $reading && $reading['sources'] > 0 && $reading['unread'] === 0 && $left === 0 && ($states['failed'] ?? 0) === 0 && ($states['waiting'] ?? 0) === 0;
@endphp
<li class="{{ $complete ? 'step-done' : '' }}">
    <span class="step-title">4. Statements from the sources</span>
    <span class="row-meta">
        @if (! $export)
            Each stored source is read and every statement is checked against its exact quote, once the sources are stored.
        @elseif (! $reading || ($reading['sources'] === 0))
            Nothing to read yet: the sources are read once they are stored (step 3).
        @else
            {{ number_format($done) }} of {{ number_format($reading['sources']) }} {{ $reading['sources'] === 1 ? 'source' : 'sources' }} read{{ $left ? ', '.number_format($left).' in the queue' : '' }}{{ ($states['failed'] ?? 0) ? ', '.number_format($states['failed']).' failed' : '' }}{{ $reading['unread'] ? ', '.number_format($reading['unread']).' not read yet' : '' }}.
            @if ($reading['found'] > 0)
                {{ number_format($reading['verified']) }} of {{ number_format($reading['found']) }} statements passed the quote check ({{ round(100 * $reading['verified'] / $reading['found']) }}%). @if (auth()->user()->is_super_admin)AI cost so far: ${{ number_format($reading['cost'], 2) }}.@else Usage so far: ${{ number_format(\App\Billing\Pricing::price($company, (float) $reading['cost']), 2) }}.@endif
            @endif
            @if ($states['waiting'] ?? 0)
                <strong>{{ number_format($states['waiting']) }} waiting for AI.</strong> See why on the statements page, fix it, then press Read the sources.
            @endif
            <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id]) }}">Open the statements</a>
        @endif
    </span>
    @if ($export && $reading && $reading['sources'] > 0 && ($canRun ?? false))
        <form method="post" action="{{ \App\Knowledge\Screens::route('families.extract', $company, [$family->id]) }}">
            @csrf
            <button type="submit" class="btn btn-sm {{ $reading['unread'] || ($states['failed'] ?? 0) || ($states['waiting'] ?? 0) ? 'btn-secondary' : 'btn-ghost' }}" @disabled($left > 0 && ! $reading['unread'] && ! ($states['failed'] ?? 0) && ! ($states['waiting'] ?? 0))><x-icon name="facts" />Read the sources</button>
        </form>
    @endif
</li>
