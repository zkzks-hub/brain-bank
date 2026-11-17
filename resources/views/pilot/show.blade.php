{{--
    One pilot (S12, docs/PILOT.md): what must be in place, and the results against its targets,
    counted live. CEOs and the Super Admin inside the company.
--}}
@extends('shell')

@section('title', $pilot->title())

@section('content')
@php
    $state = $results['state'];
    $plural = fn (int $n, string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);
    $measured = function (string $key, ?float $value) {
        if ($value === null) {
            return '–';
        }
        return match ($key) {
            'minutes_week' => number_format($value).' min',
            'seconds_card' => number_format($value).' s',
            default => rtrim(rtrim(number_format($value, 1), '0'), '.').'%',
        };
    };
    $sampleText = function (string $key, int $n) use ($plural, $results) {
        return match ($key) {
            'minutes_week' => $n === 0 ? 'No full week yet' : 'Lowest of any person in '.$plural($n, 'full week', 'full weeks'),
            'seconds_card' => 'Over '.$plural($n, 'decision', 'decisions'),
            'fast_share' => 'Of '.$plural($n, 'approval', 'approvals'),
            'accuracy' => 'Of '.$plural($n, 'card', 'cards').' approved, corrected or marked not true',
            'coverage' => 'Of '.$plural($n, 'fact', 'facts'),
            'conflicts' => $n === 0 ? 'No conflict in this family' : 'Of '.$plural($n, 'conflict', 'conflicts'),
            'test_right' => 'Of '.$plural($n, 'rated answer', 'rated answers'),
            default => '',
        };
    };
    $weeks = count($results['weeks']);
@endphp
<div class="page-head">
    <div class="stack-sm">
        <a class="back-link" href="{{ route('pilot') }}"><x-icon name="arrow-left" />Pilot</a>
        <h1>{{ $pilot->title() }}</h1>
        <div class="cluster">
            @include('pilot._state', ['state' => $state])
            <span class="muted">
                @if ($state === 'running')
                    Day {{ number_format($results['day']) }} of {{ number_format($pilot->days()) }}
                @elseif ($state === 'planned')
                    Starts {{ $pilot->starts_on->format('l j M Y') }}
                @elseif ($state === 'ended')
                    {{ $pilot->ended_at ? 'Ended early on '.$pilot->ended_at->setTimezone($pilot->timezone)->format('j M Y') : 'Ended on '.$pilot->ends_on->format('j M Y') }}
                @else
                    Cancelled before it started
                @endif
                · {{ $plural($pilot->people->count(), 'person', 'people') }} · {{ \App\Knowledge\WeeklyEmails::zoneLabel($pilot->timezone) }}
            </span>
        </div>
        @if ($pilot->note)
            <p class="measure">{{ $pilot->note }}</p>
        @endif
    </div>
    @if (in_array($state, \App\Models\Pilot::OPEN, true))
        <div class="page-head-actions"><a class="btn btn-secondary" href="{{ route('pilot.edit', $pilot->id) }}"><x-icon name="pencil" />Change</a></div>
    @endif
</div>

@if ($errors->has('pilot'))
    <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first('pilot') }}</span></p>
@endif

@if ($readiness !== null)
    @php $missing = collect($readiness)->where('ok', false)->count(); @endphp
    <section class="card stack" aria-labelledby="ready">
        <div class="stack-sm">
            <h2 id="ready">{{ $state === 'planned' ? 'Before the first day' : 'What the pilot needs' }}</h2>
            <p class="muted measure">{{ $missing === 0 ? 'Everything is in place.' : $plural($missing, 'thing is', 'things are').' not in place yet. Nothing stops the pilot, but its people cannot do the work without them.' }}</p>
        </div>
        <ul class="list pilot-checks" aria-label="Checks">
            @foreach ($readiness as $item)
                <li class="row">
                    <span class="{{ $item['ok'] ? 'chip chip-success' : 'chip chip-warning' }}"><x-icon :name="$item['ok'] ? 'check-circle' : 'alert-triangle'" /><span class="visually-hidden">{{ $item['ok'] ? 'In place:' : 'Not in place:' }}</span></span>
                    <div class="row-main">
                        <span class="row-title">{{ $item['label'] }}</span>
                        <span class="row-meta">{{ $item['detail'] }}</span>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
@endif

<section class="stack" aria-labelledby="targets">
    <div class="stack-sm">
        <h2 id="targets">Targets</h2>
        @if ($state === 'planned')
            <p class="muted measure">The results start on the first day. These are the targets the pilot is judged on.</p>
        @elseif ($state === 'cancelled')
            <p class="muted measure">The pilot was cancelled before it started, so nothing was measured.</p>
        @else
            <p class="measure"><strong>{{ number_format($results['summary']['met']) }} of {{ number_format($results['summary']['total']) }} targets met</strong>{{ $results['summary']['missed'] > 0 ? ', '.number_format($results['summary']['missed']).' missed' : '' }}.
                <span class="muted">{{ $state === 'running' ? 'Counted live; a target still open can be reached before the last day.' : 'Final: counted up to the end of the pilot.' }}</span></p>
        @endif
    </div>
    <div class="table-wrap" tabindex="0" role="region" aria-label="Table of the targets">
        <table class="table gate-table">
            <caption class="visually-hidden">Each target, what was measured and whether it is met</caption>
            <thead>
                <tr><th scope="col">Target</th><th scope="col">Result</th><th scope="col">Goal</th><th scope="col" class="num">Measured</th></tr>
            </thead>
            <tbody>
                @foreach ($results['targets'] as $key => $t)
                    <tr>
                        <th scope="row">{{ \App\Pilot\Targets::DEFAULTS[$key][3] }}<span class="row-meta">{{ \App\Pilot\Targets::DEFAULTS[$key][6] }}</span></th>
                        <td>@if ($state === 'cancelled') <span class="muted">–</span> @else @include('pilot._verdict', ['verdict' => $t['verdict']]) @endif</td>
                        <td>{{ \App\Pilot\Targets::shown($key, $t['target']) }}</td>
                        <td class="num">{{ $state === 'planned' || $state === 'cancelled' ? '–' : $measured($key, $t['measured']) }}@if ($state !== 'planned' && $state !== 'cancelled')<span class="row-meta">{{ $sampleText($key, $t['sample']) }}</span>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

@if ($state === 'running' || $state === 'ended')
    @if ($results['capped'])
        <p class="alert alert-warning"><x-icon name="alert-triangle" /><span>Only the first {{ number_format(\App\Pilot\Results::MAX_DECISIONS) }} decisions are counted.</span></p>
    @endif

    <section class="stack" aria-labelledby="people">
        <h2 id="people">By person</h2>
        <div class="table-wrap" tabindex="0" role="region" aria-label="Table of the work of each person">
            <table class="table numbers-table">
                <caption class="visually-hidden">Review work of each person on the family during the pilot</caption>
                <thead>
                    <tr>
                        <th scope="col">Person</th>
                        <th scope="col" class="num">Sessions</th>
                        <th scope="col" class="num">Minutes</th>
                        @for ($w = 1; $w <= $weeks; $w++)
                            <th scope="col" class="num">Week {{ $w }}<span class="visually-hidden"> minutes</span></th>
                        @endfor
                        <th scope="col" class="num">Cards decided</th>
                        <th scope="col" class="num">Seconds a card</th>
                        <th scope="col" class="num">Approved</th>
                        <th scope="col" class="num">Under 3 s</th>
                        <th scope="col" class="num">Corrected</th>
                        <th scope="col" class="num">Not true</th>
                        <th scope="col" class="num">Skipped</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($results['people'] as $row)
                        <tr>
                            <th scope="row">{{ $row['name'] }}</th>
                            <td class="num">{{ number_format($row['sessions']) }}</td>
                            <td class="num">{{ number_format($row['minutes']) }}</td>
                            @for ($w = 1; $w <= $weeks; $w++)
                                <td class="num">{{ number_format($row['week_minutes'][$w] ?? 0) }}</td>
                            @endfor
                            <td class="num">{{ number_format($row['decided']) }}</td>
                            <td class="num">{{ $row['median'] === null ? '–' : number_format($row['median']) }}</td>
                            <td class="num">{{ number_format($row['approved']) }}</td>
                            <td class="num">{{ number_format($row['fast']) }}</td>
                            <td class="num">{{ number_format($row['corrected']) }}</td>
                            <td class="num">{{ number_format($row['rejected']) }}</td>
                            <td class="num">{{ number_format($row['skipped']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    @php $t = $results['totals']; @endphp
                    <tr>
                        <th scope="row">Everyone</th>
                        <td class="num">{{ number_format($t['sessions']) }}</td>
                        <td class="num">{{ number_format($t['minutes']) }}</td>
                        @for ($w = 1; $w <= $weeks; $w++)
                            <td class="num">{{ number_format($t['week_minutes'][$w] ?? 0) }}</td>
                        @endfor
                        <td class="num">{{ number_format($t['decided']) }}</td>
                        <td class="num">{{ $t['median'] === null ? '–' : number_format($t['median']) }}</td>
                        <td class="num">{{ number_format($t['approved']) }}</td>
                        <td class="num">{{ number_format($t['fast']) }}</td>
                        <td class="num">{{ number_format($t['corrected']) }}</td>
                        <td class="num">{{ number_format($t['rejected']) }}</td>
                        <td class="num">{{ number_format($t['skipped']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="hint measure">Only decisions on {{ $pilot->family?->name ?? 'the family' }}'s cards count. Minutes add up the time on each card, skipped and undone ones too. Weeks run from the pilot's first day.</p>
    </section>
@endif

<section class="stack" aria-labelledby="family">
    <h2 id="family">The family now</h2>
    @php $f = $results['family']; @endphp
    <div class="stat-grid" role="group" aria-label="{{ $pilot->family?->name ?? 'The family' }} now">
        <div class="card stat"><span class="stat-note">Facts checked</span><span class="stat-value">{{ number_format($f['checked']) }}</span><span class="stat-of">of {{ number_format($f['facts']) }}</span></div>
        <div class="card stat"><span class="stat-note">Conflicts settled</span><span class="stat-value">{{ number_format($f['settled']) }}</span><span class="stat-of">of {{ number_format($f['conflicts']) }}</span></div>
        <div class="card stat"><span class="stat-note">Cards waiting</span><span class="stat-value">{{ number_format($f['waiting']) }}</span></div>
        <div class="card stat"><span class="stat-note">AI cost of the family so far</span><span class="stat-value">${{ number_format($f['cost'], 2) }}</span>
            <span class="stat-of">{{ $f['products'] > 0 ? '$'.number_format($f['cost'] / $f['products'], 3).' a product' : 'No products yet' }}{{ $f['checked'] > 0 ? ' · $'.number_format($f['cost'] / $f['checked'], 3).' a checked fact' : '' }}</span></div>
    </div>
    @if ($state === 'running' || $state === 'ended')
        <p class="hint measure">Test questions about the family asked by the pilot's people: {{ number_format($results['tests']['asked']) }}, rated {{ number_format($results['tests']['rated']) }}, right {{ number_format($results['tests']['right']) }}.</p>
    @endif
    <p><a href="{{ route('knowledge.families.show', $pilot->catalog_family_id) }}">Open the family</a></p>
</section>

@if ($state === 'running')
    <details class="card disclosure">
        <summary>End the pilot now</summary>
        <form class="stack-sm" method="post" action="{{ route('pilot.end', $pilot->id) }}">
            @csrf
            <p class="measure">The results then count up to this moment and the pilot can no longer be changed. Its last planned day is {{ $pilot->ends_on->format('j M Y') }}.</p>
            <div class="form-actions"><button type="submit" class="btn btn-danger"><x-icon name="pause" />End the pilot now</button></div>
        </form>
    </details>
@elseif ($state === 'planned')
    <details class="card disclosure">
        <summary>Cancel this pilot</summary>
        <form class="stack-sm" method="post" action="{{ route('pilot.cancel', $pilot->id) }}">
            @csrf
            <p class="measure">It has not started, so nothing is lost. It stays in the list as cancelled, and another pilot can be planned.</p>
            <div class="form-actions"><button type="submit" class="btn btn-danger"><x-icon name="x" />Cancel the pilot</button></div>
        </form>
    </details>
@endif
@endsection
