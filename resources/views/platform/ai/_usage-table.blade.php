{{-- One grouping of the month's calls. $rows: name, calls, ok_calls, input_tokens, output_tokens, cost. $title names the first column. --}}
<div class="table-wrap">
    <table class="table">
        <caption class="visually-hidden">Usage by {{ strtolower($title) }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ $title }}</th>
                <th scope="col" class="num">Calls</th>
                <th scope="col" class="num">Valid</th>
                <th scope="col" class="num">Tokens in · out</th>
                <th scope="col" class="num">Cost $</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <th scope="row">{{ $row->name }}</th>
                    <td class="num">{{ number_format($row->calls) }}</td>
                    <td class="num">{{ number_format($row->ok_calls) }}</td>
                    <td class="num nowrap">{{ number_format($row->input_tokens) }} · {{ number_format($row->output_tokens) }}</td>
                    <td class="num">{{ number_format((float) $row->cost, 4) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
