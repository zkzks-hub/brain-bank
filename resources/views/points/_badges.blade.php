{{--
    A person's badges (S10 part 2, docs/REWARDS.md "Badges"): each badge, earned or not, with its progress where it
    has a count, and the next one within reach. compact: only the badges earned and the next one (My profile, a person's page).
    Needs: $badges (App\Rewards\Badges::forPerson), $own (the viewer's own), $compact.
--}}
@php
    $compact ??= false;
    $shown = collect($badges['badges'])->filter(fn (array $b) => ! $compact || $b['earned'] !== null || $b['key'] === $badges['next']);
@endphp
@if ($shown->isEmpty())
    <p class="muted">{{ $own ? 'No badges yet. The first one comes with your first review session.' : 'No badges yet.' }}</p>
@else
    <ul class="list badge-list">
        @foreach ($shown as $badge)
            @php
                $next = $badge['key'] === $badges['next'];
                $part = $badge['need'] ? min($badge['have'] ?? 0, $badge['need']) : null;
            @endphp
            <li @class(['badge-item', 'badge-earned' => $badge['earned'] !== null])>
                <div class="row">
                    <span class="badge-mark" aria-hidden="true"><x-icon name="award" /></span>
                    <span class="row-main">
                        <span class="row-title">
                            {{ $badge['name'] }}
                            @if ($badge['earned'])
                                <span class="chip chip-brass">Earned <time datetime="{{ $badge['earned']->toIso8601String() }}">{{ $badge['earned']->format('j M Y') }}</time></span>
                            @elseif ($next)
                                <span class="chip chip-info">Next within reach</span>
                            @endif
                        </span>
                        <span class="row-meta">{{ $badge['about'] }}</span>
                        @if (! $badge['earned'] && $badge['need'] && $badge['have'] !== null)
                            <x-meter class="badge-meter" :parts="[['value' => $part, 'label' => 'done', 'class' => 'meter-a'], ['value' => $badge['need'] - $part, 'label' => 'to go', 'class' => 'meter-c']]"
                                :label="number_format($part).' of '.number_format($badge['need'])" />
                            <span class="row-meta">{{ number_format($part) }} of {{ number_format($badge['need']) }}</span>
                        @elseif (! $badge['earned'] && $badge['key'] === 'published' && $badge['have'] === null)
                            <span class="row-meta">The count of public facts cannot be read right now.</span>
                        @endif
                    </span>
                </div>
            </li>
        @endforeach
    </ul>
@endif
