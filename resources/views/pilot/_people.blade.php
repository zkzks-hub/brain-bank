{{-- The work of each person in a pilot (its page and its report). Needs $results. --}}
@php $weeks = count($results['weeks']); @endphp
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
