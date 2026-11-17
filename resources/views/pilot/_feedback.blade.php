{{--
    What the pilot's people said (App\Pilot\Feedback): the count of each answer and each person's
    answers with their name. Needs $pilot, $feedback (Feedback::summary) and $feedbackStatus.
--}}
<section class="stack" aria-labelledby="feedback">
    <div class="stack-sm">
        <h2 id="feedback">What its people said</h2>
        <p class="muted measure">
            @switch($feedbackStatus)
                @case('waiting')
                    Three short questions open for the pilot's people on {{ \App\Pilot\Feedback::opensOn($pilot)->format('l j M Y') }}, its last {{ \App\Pilot\Feedback::OPEN_DAYS }} days. They are told on the bell then.
                    @break
                @case('open')
                    {{ number_format($feedback['answered']) }} of {{ number_format($feedback['people']) }} {{ $feedback['people'] === 1 ? 'person' : 'people' }} answered. The feedback stays open until the decision; each person can change their answers until then.
                    @break
                @default
                    {{ number_format($feedback['answered']) }} of {{ number_format($feedback['people']) }} {{ $feedback['people'] === 1 ? 'person' : 'people' }} answered. The feedback closed with the decision.
            @endswitch
        </p>
    </div>
    @if ($feedback['answered'] > 0)
        <div class="table-wrap" tabindex="0" role="region" aria-label="Table of the answers">
            <table class="table pilot-answers">
                <caption class="visually-hidden">How many people gave each answer</caption>
                <thead>
                    <tr><th scope="col">Question</th><th scope="col">Answers</th></tr>
                </thead>
                <tbody>
                    @foreach (\App\Pilot\Feedback::QUESTIONS as $key => [$question, $answers])
                        <tr>
                            <th scope="row">{{ $question }}</th>
                            <td>
                                <ul class="pilot-counts">
                                    @foreach ($answers as $value => $words)
                                        <li><strong>{{ number_format($feedback['counts'][$key][$value]) }}</strong> {{ $words }}</li>
                                    @endforeach
                                </ul>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <ul class="list card" aria-label="Each person's answers">
            @foreach ($feedback['rows'] as $row)
                <li class="row pilot-answer">
                    <div class="row-main">
                        <span class="row-title">{{ $row['name'] }}</span>
                        <span class="row-meta">Phone: {{ \App\Pilot\Feedback::answer('phone', $row['phone']) }} · Work: {{ \App\Pilot\Feedback::answer('ease', $row['ease']) }} · Worth it: {{ \App\Pilot\Feedback::answer('worth', $row['worth']) }}</span>
                        @if ($row['note'])
                            <p class="added-text">{{ $row['note'] }}</p>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($feedback['missing'] !== [] && $feedbackStatus !== 'waiting')
        <p class="hint measure">Not answered{{ $feedbackStatus === 'open' ? ' yet' : '' }}: {{ implode(', ', $feedback['missing']) }}.</p>
    @endif
</section>
