{{--
    "My numbers" (system plan 6.1; App\Knowledge\Numbers): one person's work in one company, this week,
    this month and all time. $numbers is Numbers::for(); $who is "you" or the person's name.
--}}
@php
    $rows = \App\Knowledge\Numbers::ROWS;
    $parts = \App\Knowledge\Numbers::PARTS;
    $periods = $numbers['periods'];
@endphp
@if (\App\Knowledge\Numbers::empty($numbers))
    <p class="muted">Nothing yet in {{ $company->name }}. Sessions, cards decided, statements added and test questions asked are counted here.</p>
@else
    {{-- Focusable: on a narrow phone the table scrolls sideways inside its frame. --}}
    <div class="table-wrap" tabindex="0" role="region" aria-label="Numbers of {{ $who }}">
        <table class="table numbers-table">
            <caption class="visually-hidden">Numbers of {{ $who }} in {{ $company->name }}, this week, this month and all time</caption>
            <thead>
                <tr>
                    <td></td>
                    @foreach ($periods as $period)
                        <th scope="col" class="num">{{ $period['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $key => $label)
                    <tr @class(['numbers-part' => in_array($key, $parts, true)])>
                        <th scope="row">{{ $label }}</th>
                        @foreach (array_keys($periods) as $period)
                            <td class="num">{{ number_format($numbers['numbers'][$key][$period]) }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
<p class="hint">This week began on Monday {{ $periods['week']['from']->format('j M') }} and this month on the 1st, in {{ \App\Knowledge\WeeklyEmails::zoneLabel($numbers['timezone']) }} time. Undone decisions do not count, and skipped cards are not part of cards decided.</p>
