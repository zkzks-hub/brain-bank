{{-- The targets table of a pilot (its page and its report). Needs $results and $state. --}}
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
                    <td class="num">{{ $state === 'planned' || $state === 'cancelled' ? '–' : \App\Pilot\Targets::measuredText($key, $t['measured']) }}@if ($state !== 'planned' && $state !== 'cancelled')<span class="row-meta">{{ \App\Pilot\Targets::sampleText($key, $t['sample']) }}</span>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
