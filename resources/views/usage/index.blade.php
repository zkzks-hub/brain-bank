{{--
    The company's usage and invoices (docs/BILLING.md): one month at the company's price, by kind of
    work and by person, and the invoices. Prices only. The company's CEOs and the Super Admin inside it.
--}}
@extends('shell')

@section('title', 'Usage')

@section('content')
@php($money = fn ($value) => '$'.number_format((float) $value, 2))
<div class="page-head">
    <div class="stack-sm">
        <h1>Usage</h1>
        <p class="muted measure">What {{ $company->name }}'s work in {{ config('app.name') }} adds up to each month, in US dollars. An invoice is made after each month ends. Months follow UTC.</p>
    </div>
</div>

<nav class="cluster" aria-label="Months">
    @if ($previous)
        <a class="btn btn-ghost btn-sm" href="{{ route('usage', ['month' => $previous->format('Y-m')]) }}"><x-icon name="arrow-left" />{{ $previous->format('F Y') }}</a>
    @endif
    <strong aria-current="page">{{ $month->format('F Y') }}</strong>
    @if ($next)
        <a class="btn btn-ghost btn-sm" href="{{ route('usage', ['month' => $next->format('Y-m')]) }}">{{ $next->format('F Y') }}<x-icon name="arrow-right" /></a>
    @endif
</nav>

<div class="stat-grid" role="group" aria-label="{{ $month->format('F Y') }}">
    <div class="card stat">
        <span class="stat-note">{{ $closed ? 'Usage in '.$month->format('F') : 'Usage so far this month' }}</span>
        <span class="stat-value">{{ $money($usage['amount']) }}</span>
        @unless ($closed)<span class="stat-of">Can still grow until {{ $month->endOfMonth()->format('j M') }}</span>@endunless
    </div>
    <div class="card stat"><span class="stat-note">Tasks done</span><span class="stat-value">{{ number_format($usage['runs']) }}</span></div>
    <div class="card stat">
        <span class="stat-note">Invoice</span>
        @if ($invoice)
            <span class="stat-value"><a href="{{ route('usage.invoices.show', $invoice->id) }}">{{ $invoice->number }}</a></span>
            <span class="stat-of">@include('billing._status', ['invoice' => $invoice])</span>
        @else
            <span class="stat-value">—</span>
            <span class="stat-of">{{ $closed ? 'Not issued yet' : 'Made after the month ends' }}</span>
        @endif
    </div>
</div>

@if ($usage['runs'] === 0)
    <section class="card empty stack">
        <h2>No usage in {{ $month->format('F Y') }}</h2>
        <p class="muted">Usage appears here as soon as work is done for {{ $company->name }}, such as reading a product's source files or answering a question in Ask.</p>
    </section>
@else
    <div class="usage-grid">
        <section class="stack" aria-labelledby="by-work">
            <h2 id="by-work">By kind of work</h2>
            @include('usage._table', ['title' => 'Work', 'rows' => $usage['lines'], 'name' => 'label', 'total' => $usage['amount']])
        </section>
        <section class="stack" aria-labelledby="by-person">
            <h2 id="by-person">By person</h2>
            @include('usage._table', ['title' => 'Person', 'rows' => $usage['people'], 'name' => 'name', 'total' => null])
            <p class="hint">Automatic work runs on its own, without a person starting it. Each line is rounded to the cent.</p>
        </section>
    </div>
@endif

<section class="stack" aria-labelledby="invoices">
    <h2 id="invoices">Invoices</h2>
    @if ($invoices->isEmpty())
        <p class="muted">No invoices yet. The first one comes after the first month with usage ends.</p>
    @else
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">{{ $company->name }}'s invoices, newest first</caption>
                <thead>
                    <tr>
                        <th scope="col">Invoice</th>
                        <th scope="col">Month</th>
                        <th scope="col" class="num">Amount</th>
                        <th scope="col">Due on</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="visually-hidden">Download</span></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoices as $row)
                        <tr>
                            <th scope="row"><a href="{{ route('usage.invoices.show', $row->id) }}">{{ $row->number }}</a></th>
                            <td class="nowrap">{{ $row->monthLabel() }}</td>
                            <td class="num">{{ $money($row->amount) }}</td>
                            <td class="nowrap">{{ $row->due_on?->format('j M Y') ?? '—' }}</td>
                            <td>@include('billing._status', ['invoice' => $row])</td>
                            <td class="num"><a class="btn btn-ghost btn-sm" href="{{ route('usage.invoices.csv', $row->id) }}"><x-icon name="download" />CSV<span class="visually-hidden"> of invoice {{ $row->number }}</span></a></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $invoices->links() }}
    @endif
</section>
@endsection
