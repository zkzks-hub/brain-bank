{{-- Platform: one company's month at cost and at its price, the invoice for it, and its invoice history. Super Admin only. --}}
@extends('shell')

@section('title', 'Billing · '.$company->name)

@section('content')
@php($money = fn ($value) => '$'.number_format((float) $value, 2))
<a class="back-link" href="{{ route('platform.billing', ['month' => $month->format('Y-m')]) }}"><x-icon name="arrow-left" />Billing</a>
<div class="page-head">
    <div class="stack-sm">
        <h1>{{ $company->name }}</h1>
        <p class="muted measure">
            Margin {{ \App\Billing\Pricing::label($margin) }}, {{ $marginSource === 'contract' ? 'set on the contract' : 'the platform default' }}{{ $closed ? ' at the end of '.$month->format('F') : ' today' }}.
            <a href="{{ route('platform.companies.show', $company) }}">Contracts</a>
        </p>
    </div>
</div>

<nav class="cluster" aria-label="Months">
    <a class="btn btn-ghost btn-sm" href="{{ route('platform.billing.show', [$company, 'month' => $previous->format('Y-m')]) }}"><x-icon name="arrow-left" />{{ $previous->format('F Y') }}</a>
    <strong aria-current="page">{{ $month->format('F Y') }}</strong>
    @if ($next)
        <a class="btn btn-ghost btn-sm" href="{{ route('platform.billing.show', [$company, 'month' => $next->format('Y-m')]) }}">{{ $next->format('F Y') }}<x-icon name="arrow-right" /></a>
    @endif
</nav>

<div class="stat-grid" role="group" aria-label="{{ $month->format('F Y') }}">
    <div class="card stat"><span class="stat-note">Cost</span><span class="stat-value">${{ number_format($usage['cost'], 4) }}</span></div>
    <div class="card stat"><span class="stat-note">Price</span><span class="stat-value">{{ $money($usage['amount']) }}</span>
        @if (count($usage['margins']) > 1)<span class="stat-of">More than one margin in the month</span>@endif</div>
    <div class="card stat"><span class="stat-note">Profit</span><span class="stat-value">{{ $money($usage['amount'] - $usage['cost']) }}</span></div>
    <div class="card stat"><span class="stat-note">Tasks</span><span class="stat-value">{{ number_format($usage['runs']) }}</span></div>
</div>

<section class="card stack" aria-labelledby="invoice">
    <h2 id="invoice">Invoice for {{ $month->format('F Y') }}</h2>
    @error('month')
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>{{ $message }}</span></p>
    @enderror
    @if ($invoice)
        <p class="cluster"><a href="{{ route('platform.billing.invoices.show', [$company, $invoice->id]) }}">{{ $invoice->number }}</a> @include('billing._status', ['invoice' => $invoice]) <span>{{ $money($invoice->amount) }}, issued {{ $invoice->issued_on->format('j M Y') }}</span></p>
    @elseif (! $closed)
        <p class="muted">The month is still running. Its invoice can be issued from {{ $month->addMonth()->format('j F Y') }}.</p>
    @elseif ($usage['amount'] <= 0)
        <p class="muted">Nothing to invoice: no paid usage in {{ $month->format('F Y') }}.</p>
    @else
        <p>Issuing copies the lines below, the company name and today's billing settings into invoice {{ \App\Billing\Invoices::settings()['invoice_prefix'] }}-{{ now()->format('Y') }}-…, which never changes after that. {{ $company->name }}'s CEOs see it right away on their Usage page.</p>
        <form method="post" action="{{ route('platform.billing.issue', $company) }}">
            @csrf
            <input type="hidden" name="month" value="{{ $month->format('Y-m') }}">
            <button type="submit" class="btn"><x-icon name="check" />Issue invoice for {{ $money($usage['amount']) }}</button>
        </form>
    @endif
</section>

@if ($usage['runs'] > 0)
    <section class="stack" aria-labelledby="lines">
        <h2 id="lines">By kind of work</h2>
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">{{ $company->name }}'s usage in {{ $month->format('F Y') }}, at cost and at its price</caption>
                <thead>
                    <tr>
                        <th scope="col">Work</th>
                        <th scope="col" class="num">Tasks</th>
                        <th scope="col" class="num">Cost</th>
                        <th scope="col" class="num">Price</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($usage['lines'] as $line)
                        <tr>
                            <th scope="row">{{ $line['label'] }} <span class="row-meta">{{ \App\Ai\Tasks::ALL[$line['task']]['label'] ?? $line['task'] }}</span></th>
                            <td class="num">{{ number_format($line['runs']) }}</td>
                            <td class="num">${{ number_format($line['cost'], 4) }}</td>
                            <td class="num">{{ $money($line['amount']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

<section class="stack" aria-labelledby="history">
    <h2 id="history">All invoices of {{ $company->name }}</h2>
    @if ($history->isEmpty())
        <p class="muted">None yet.</p>
    @else
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">{{ $company->name }}'s invoices, newest first</caption>
                <thead>
                    <tr><th scope="col">Invoice</th><th scope="col">Month</th><th scope="col" class="num">Amount</th><th scope="col" class="num">Profit</th><th scope="col">Status</th></tr>
                </thead>
                <tbody>
                    @foreach ($history as $row)
                        <tr>
                            <th scope="row"><a href="{{ route('platform.billing.invoices.show', [$company, $row->id]) }}">{{ $row->number }}</a></th>
                            <td class="nowrap">{{ $row->monthLabel() }}</td>
                            <td class="num">{{ $money($row->amount) }}</td>
                            <td class="num">{{ $row->status === 'void' ? '—' : $money((float) $row->amount - (float) $row->cost) }}</td>
                            <td>@include('billing._status', ['invoice' => $row])</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        {{ $history->links() }}
    @endif
</section>
@endsection
