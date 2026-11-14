{{-- Platform: monthly AI spending caps (overall, provider, task, company) with this month's spend. Super Admin only. --}}
@extends('shell')

@section('title', 'Caps')

@section('content')
<div class="page-head">
    <div class="stack-sm">
        <h1>Spending caps</h1>
        <p class="muted measure">A monthly limit in US dollars. At {{ \App\Ai\Caps::alertPercent() }} % the AI screens warn; at 100 % new requests in that scope stop until the month ends or the cap is raised. The request that crosses the line still finishes. Leave a cap empty for no limit; 0 stops every request in it. {{ $month->format('F Y') }} so far, UTC.</p>
    </div>
</div>
@include('platform.ai._tabs', ['tab' => 'caps'])

<form class="stack" method="post" action="{{ route('platform.ai.caps.update') }}" novalidate>
    @csrf
    @method('put')
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the amounts marked below.</span></p>
    @endif

    @foreach ($sections as $scope => $section)
        <section class="stack-sm" aria-labelledby="caps-{{ $scope }}">
            <div class="stack-xs">
                <h2 id="caps-{{ $scope }}">{{ $section['title'] }}</h2>
                <p class="muted">{{ $section['about'] }}</p>
            </div>
            @if ($section['rows'] === [])
                <p class="card muted">Nothing here yet.</p>
            @else
                <div class="table-wrap">
                    <table class="table">
                        <caption class="visually-hidden">Caps: {{ $section['title'] }}</caption>
                        <thead>
                            <tr>
                                <th scope="col">{{ $scope === 'overall' ? 'Scope' : \Illuminate\Support\Str::singular($section['title']) }}</th>
                                <th scope="col" class="num">Spent this month $</th>
                                <th scope="col">Monthly cap $</th>
                                <th scope="col">State</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($section['rows'] as $row)
                                @php
                                    $key = $row['ref'] === '' ? 'all' : $row['ref'];
                                    $field = "caps.{$scope}.{$key}";
                                    $id = "cap-{$scope}-{$key}";
                                    $error = $errors->first($field);
                                    $value = old($field, $row['cap'] === null ? '' : number_format($row['cap'], 2, '.', ''));
                                @endphp
                                <tr>
                                    <th scope="row">
                                        <span class="row-main">
                                            <label for="{{ $id }}">{{ $row['name'] }}</label>
                                            @if ($row['note'])<span class="row-meta">{{ $row['note'] }}</span>@endif
                                        </span>
                                    </th>
                                    <td class="num">{{ number_format($row['spent'], 4) }}</td>
                                    <td>
                                        <input class="input cap-input" type="number" inputmode="decimal" step="0.01" min="0" max="1000000"
                                            id="{{ $id }}" name="caps[{{ $scope }}][{{ $key }}]" value="{{ $value }}" placeholder="No cap"
                                            @if ($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @endif>
                                        @if ($error)
                                            <p class="field-error" id="{{ $id }}-error"><x-icon name="alert-circle" />{{ $error }}</p>
                                        @endif
                                    </td>
                                    <td>
                                        @if ($row['state'] === 'none')
                                            <span class="muted">No cap</span>
                                        @else
                                            <span class="cap-state">
                                                @if ($row['state'] === 'reached')
                                                    <span class="chip chip-danger"><x-icon name="pause" />Stopped · {{ $row['percent'] }} %</span>
                                                @elseif ($row['state'] === 'alert')
                                                    <span class="chip chip-warning"><x-icon name="alert-triangle" />{{ $row['percent'] }} % used</span>
                                                @else
                                                    <span class="chip chip-success"><x-icon name="check" />{{ $row['percent'] }} % used</span>
                                                @endif
                                                <x-meter :parts="[['value' => min($row['spent'], $row['limit']), 'label' => 'spent', 'class' => $row['state'] === 'ok' ? 'meter-a' : 'meter-b'], ['value' => max(0, $row['limit'] - $row['spent']), 'label' => 'left', 'class' => 'meter-c']]"
                                                    :label="'$'.number_format($row['spent'], 2).' of $'.number_format($row['limit'], 2).' spent'" />
                                            </span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endforeach

    <div class="form-actions">
        <button type="submit" class="btn">Save caps</button>
    </div>
</form>
@endsection
