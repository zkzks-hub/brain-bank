{{-- Family pipeline, step 6: drafted answers and review cards, routed by topic (docs/KNOWLEDGE.md, part 3). --}}
@php
    $lanes = $cards['lanes'] ?? [];
    $conflicts = ($lanes[1] ?? 0) + ($lanes[2] ?? 0);
@endphp
<li class="{{ $cards && $cards['waiting'] === 0 && ($cards['statuses']['done'] ?? 0) > 0 ? 'step-done' : '' }}">
    <span class="step-title">6. Review cards</span>
    <span class="row-meta">
        @if (! $export || ! $cards || array_sum($cards['statuses']) === 0)
            Facts that need a person become cards, with answers AI drafts to the family questions. Each card reaches the department that holds its topic.
        @else
            {{ number_format($cards['waiting']) }} {{ $cards['waiting'] === 1 ? 'card waits' : 'cards wait' }} for review:
            @if ($conflicts)<strong>{{ number_format($conflicts) }} where sources disagree</strong>,@endif
            {{ number_format($lanes[3] ?? 0) }} drafted answers, {{ number_format($lanes[4] ?? 0) }} claims of the product page.
        @endif
        @if ($draftState)
            Family questions: {{ mb_strtolower(\App\Models\Draft::STATUSES[$draftState->status] ?? $draftState->status) }}.
        @endif
        @if ($export)
            <a href="{{ \App\Knowledge\Screens::route('families.cards', $company, [$family->id]) }}">Open the cards</a>
        @endif
    </span>
</li>
