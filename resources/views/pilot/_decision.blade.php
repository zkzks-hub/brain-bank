{{--
    The decision an ended pilot ends with (App\Pilot\Decisions): go, extend or no-go with the reason.
    Needs $pilot, $feedback (App\Pilot\Feedback::summary) and $canPlanNext.
--}}
@php
    $decided = $pilot->decision !== null;
    $choice = old('decision', $pilot->decision);
    $missing = count($feedback['missing']);
@endphp
<section class="card stack pilot-decision" aria-labelledby="decision">
    <div class="stack-sm">
        <h2 id="decision">{{ $decided ? 'Decision' : 'Decide: go, extend or no-go' }}</h2>
        @if ($decided)
            <p class="cluster">
                @include('pilot._decision_chip', ['decision' => $pilot->decision])
                <span>{{ \App\Pilot\Decisions::DECISIONS[$pilot->decision][1] ?? '' }}</span>
            </p>
            <p class="added-text">{{ $pilot->decision_reason }}</p>
            <p class="hint">Decided by {{ $pilot->decider?->name ?? 'a former member' }} on {{ $pilot->decided_at?->setTimezone($pilot->timezone)->format('j M Y, H:i') }}. The feedback closed then.</p>
            @if ($pilot->decision === 'extend' && $canPlanNext)
                <p><a class="btn btn-secondary" href="{{ route('pilot.create', ['from' => $pilot->id]) }}"><x-icon name="plus" />Plan the next pilot of {{ $pilot->family?->name ?? 'this family' }}</a></p>
            @endif
        @else
            <p class="measure">The pilot has ended. Read the targets and what its people said below, then decide whether the next families follow.</p>
            <p class="hint measure">
                Feedback: {{ number_format($feedback['answered']) }} of {{ number_format($feedback['people']) }} {{ $feedback['people'] === 1 ? 'person' : 'people' }} answered.
                @if ($missing > 0)
                    Not yet: {{ implode(', ', $feedback['missing']) }}. Deciding closes the feedback, so wait for them if you can.
                @endif
            </p>
        @endif
    </div>

    @if ($decided)
        <details class="disclosure" @if ($errors->has('decision') || $errors->has('reason')) open @endif>
            <summary>Change the decision</summary>
            @include('pilot._decision_form', ['choice' => $choice, 'changing' => true])
        </details>
    @else
        @include('pilot._decision_form', ['choice' => $choice, 'changing' => false])
    @endif
</section>
