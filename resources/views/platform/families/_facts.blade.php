{{-- Family pipeline, step 5: the cross-check of the statements into facts (docs/KNOWLEDGE.md, part 2). --}}
@php
    $agreements = $facts['agreements'] ?? [];
    $due = $facts['checks']['due'] ?? 0;
    $conflicts = $agreements['conflict'] ?? 0;
@endphp
<li class="{{ $facts && $facts['facts'] > 0 && ! $due && ! ($facts['checks']['failed'] ?? 0) ? 'step-done' : '' }}">
    <span class="step-title">5. Facts: sources compared</span>
    <span class="row-meta">
        @if (! $export || ! $facts || ($facts['facts'] === 0 && ! $due))
            The kept statements are compared across sources without AI, as each source is read: one source, sources agree, or sources disagree.
        @else
            {{ number_format($facts['facts']) }} {{ $facts['facts'] === 1 ? 'fact' : 'facts' }} on {{ number_format($facts['products']) }} {{ $facts['products'] === 1 ? 'product' : 'products' }}:
            @if ($conflicts)<strong>{{ number_format($conflicts) }} where sources disagree</strong>,@endif
            {{ number_format($agreements['agree'] ?? 0) }} where they agree, {{ number_format($agreements['single'] ?? 0) }} from one source.
            @if ($due)
                {{ number_format($due) }} {{ $due === 1 ? 'product is' : 'products are' }} being checked.
            @endif
            @if (\App\Knowledge\Screens::onDesk())
                <a href="{{ route('knowledge.facts', ['family' => $family->id, 'show' => 'all']) }}">Open the facts</a>
                @if (auth()->user()->is_super_admin)
                    · <a href="{{ route('platform.companies.families.facts', [$company, $family->id]) }}">Cross-check details</a>
                @endif
            @else
                <a href="{{ route('platform.companies.families.facts', [$company, $family->id]) }}">Open the facts</a>
            @endif
        @endif
    </span>
</li>
