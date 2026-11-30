{{--
    Family pipeline, step 4: reading the stored sources and the quote check (docs/KNOWLEDGE.md).
    Drawn on the page and again for its live updates (CatalogFamilyController::live, public/js/live.js),
    so it takes all it shows from its parameters: $company, $family, $export, $reading
    (Extractor::summary), $progress (App\Knowledge\ReadingProgress::of) and $canRun (K1).
    The AI cost is for the Super Admin; the company's people see its price, "Usage" (docs/BILLING.md).
--}}
@php
    $progress ??= \App\Knowledge\ReadingProgress::of($family, $reading);
    $states = $reading['states'] ?? [];
    $phase = $progress['phase'];
    $left = $progress['left'];
    $failed = $progress['failed'];
    $waiting = $progress['waiting'];
    $complete = $export && $phase === 'done';
    $paused = $family->readingIsPaused();
    $headline = ['reading' => 'Reading now', 'paused' => 'Stopped', 'waiting' => 'Waiting for AI'][$phase] ?? null;
@endphp
<li class="{{ $complete ? 'step-done' : '' }}" data-live-part="reading">
    <span class="step-title">4. Statements from the sources</span>
    @if ($export && $headline)
        <span class="reading-now reading-{{ $phase }}">
            <x-thinking :busy="$phase === 'reading'" />
            <span><strong>{{ $headline }}</strong> · {{ $progress['percent'] }}%</span>
        </span>
    @endif
    @if ($export && $progress['total'] > 0)
        <span class="reading-bar" role="progressbar" aria-label="Sources read" aria-valuemin="0" aria-valuemax="{{ $progress['total'] }}" aria-valuenow="{{ min($progress['done'], $progress['total']) }}" aria-valuetext="{{ number_format($progress['done']) }} of {{ number_format($progress['total']) }} sources read">
            <x-meter aria-hidden="true" :parts="[
                ['value' => min($progress['done'], $progress['total']), 'label' => 'read', 'class' => 'meter-a'],
                ['value' => max(0, $progress['total'] - $progress['done']), 'label' => 'left', 'class' => 'meter-c'],
            ]" />
        </span>
    @endif
    <span class="row-meta">
        @if (! $export)
            Each stored source is read and every statement is checked against its exact quote, once the sources are stored.
        @elseif ($phase === 'none')
            Nothing to read yet: the sources are read once they are stored (step 3).
        @else
            {{ number_format($progress['done']) }} of {{ number_format($progress['total']) }} {{ $progress['total'] === 1 ? 'source' : 'sources' }} read{{ $left ? ', '.number_format($left).($paused ? ' left' : ' in the queue') : '' }}{{ $failed ? ', '.number_format($failed).' failed' : '' }}{{ $progress['unread'] ? ', '.number_format($progress['unread']).' not read yet' : '' }}.
            @if ($reading['found'] > 0)
                {{ number_format($reading['verified']) }} of {{ number_format($reading['found']) }} statements passed the quote check ({{ round(100 * $reading['verified'] / $reading['found']) }}%). @if (auth()->user()->is_super_admin)AI cost so far: ${{ number_format($reading['cost'], 2) }}.@else Usage so far: ${{ number_format(\App\Billing\Pricing::price($company, (float) $reading['cost']), 2) }}.@endif
            @endif
            @if ($paused)
                Stopped {{ $family->reading_paused_at->format('j M Y, H:i') }} UTC. What was read is kept; Resume reading goes on from there.
            @elseif ($phase === 'reading')
                This step updates by itself.
            @endif
            @if ($waiting)
                <strong>{{ number_format($waiting) }} waiting for AI.</strong> See why on the statements page, fix it, then press Read the sources.
            @endif
            <a href="{{ \App\Knowledge\Screens::route('families.statements', $company, [$family->id]) }}">Open the statements</a>
        @endif
    </span>
    @if ($export && $progress['total'] > 0 && ($canRun ?? false))
        <span class="cluster reading-actions">
            @if ($paused)
                <form method="post" action="{{ \App\Knowledge\Screens::route('families.reading.resume', $company, [$family->id]) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-secondary"><x-icon name="play" />Resume reading</button>
                </form>
            @else
                @if ($left > 0)
                    <form method="post" action="{{ \App\Knowledge\Screens::route('families.reading.pause', $company, [$family->id]) }}">
                        @csrf
                        <button type="submit" class="btn btn-sm btn-ghost"><x-icon name="pause" />Stop reading</button>
                    </form>
                @endif
                {{-- While everything is queued, Stop reading is the only thing to do. --}}
                @unless ($left > 0 && ! $progress['unread'] && ! $failed && ! $waiting)
                    <form method="post" action="{{ \App\Knowledge\Screens::route('families.extract', $company, [$family->id]) }}">
                        @csrf
                        <button type="submit" class="btn btn-sm {{ $progress['unread'] || $failed || $waiting ? 'btn-secondary' : 'btn-ghost' }}"><x-icon name="facts" />Read the sources</button>
                    </form>
                @endunless
            @endif
        </span>
    @endif
</li>
