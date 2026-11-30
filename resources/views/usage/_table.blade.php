{{-- One grouping of a month's usage at the company's price. $rows: arrays with $name, runs, amount. $total adds a total row. --}}
<div class="table-wrap">
    <table class="table">
        <caption class="visually-hidden">Usage by {{ strtolower($title) }}</caption>
        <thead>
            <tr>
                <th scope="col">{{ $title }}</th>
                <th scope="col" class="num">Tasks</th>
                <th scope="col" class="num">Amount $</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <th scope="row">{{ $row[$name] }}</th>
                    <td class="num">{{ number_format($row['runs']) }}</td>
                    <td class="num">{{ number_format($row['amount'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        @if ($total !== null)
            <tfoot>
                <tr>
                    <th scope="row">Total</th>
                    <td class="num">{{ number_format(array_sum(array_column($rows, 'runs'))) }}</td>
                    <td class="num"><strong>{{ number_format($total, 2) }}</strong></td>
                </tr>
            </tfoot>
        @endif
    </table>
</div>
