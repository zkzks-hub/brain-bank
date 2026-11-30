{{-- Platform: billing. Every company's month at cost and at its price, its invoice, and the billing settings. Super Admin only. --}}
@extends('shell')

@section('title', 'Billing')

@section('content')
@php($money = fn ($value) => '$'.number_format((float) $value, 2))
<div class="page-head">
    <div class="stack-sm">
        <h1>Billing</h1>
        <p class="muted measure">Each company pays what its work cost plus your margin. Its CEOs see the price on their Usage page, never the cost. Issue an invoice once a month has ended; payment stays offline. Months follow UTC.</p>
    </div>
</div>

<nav class="cluster" aria-label="Months">
    <a class="btn btn-ghost btn-sm" href="{{ route('platform.billing', ['month' => $previous->format('Y-m')]) }}"><x-icon name="arrow-left" />{{ $previous->format('F Y') }}</a>
    <strong aria-current="page">{{ $month->format('F Y') }}</strong>
    @if ($next)
        <a class="btn btn-ghost btn-sm" href="{{ route('platform.billing', ['month' => $next->format('Y-m')]) }}">{{ $next->format('F Y') }}<x-icon name="arrow-right" /></a>
    @endif
</nav>
@unless ($closed)
    <p class="alert alert-info" role="note"><x-icon name="info" /><span>{{ $month->format('F Y') }} is still running: the amounts can still grow, and its invoices can be issued from {{ $month->addMonth()->format('j F') }}.</span></p>
@endunless

<section class="stack" aria-labelledby="companies">
    <h2 id="companies">Companies with usage</h2>
    @if ($rows->isEmpty())
        <p class="card empty muted">No company had paid usage in {{ $month->format('F Y') }}.</p>
    @else
        <div class="table-wrap">
            <table class="table">
                <caption class="visually-hidden">Usage of each company in {{ $month->format('F Y') }}</caption>
                <thead>
                    <tr>
                        <th scope="col">Company</th>
                        <th scope="col" class="num">Cost</th>
                        <th scope="col">Margin</th>
                        <th scope="col" class="num">Price</th>
                        <th scope="col" class="num">Profit</th>
                        <th scope="col">Invoice</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        @php($u = $row['usage'])
                        <tr>
                            <th scope="row"><a href="{{ route('platform.billing.show', [$row['company'], 'month' => $month->format('Y-m')]) }}">{{ $row['company']->name }}</a></th>
                            <td class="num">${{ number_format($u['cost'], 4) }}</td>
                            <td class="nowrap">{{ count($u['margins']) === 1 ? \App\Billing\Pricing::label($u['margins'][0]) : (count($u['margins']) > 1 ? 'Mixed' : '—') }}</td>
                            <td class="num">{{ $money($u['amount']) }}</td>
                            <td class="num">{{ $money($u['amount'] - $u['cost']) }}</td>
                            <td>
                                @if ($row['invoice'])
                                    <a href="{{ route('platform.billing.invoices.show', [$row['company'], $row['invoice']->id]) }}">{{ $row['invoice']->number }}</a>
                                    @include('billing._status', ['invoice' => $row['invoice']])
                                @else
                                    <span class="muted">{{ $closed ? 'Not issued' : 'After the month' }}</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        <td class="num">${{ number_format($rows->sum(fn ($row) => $row['usage']['cost']), 4) }}</td>
                        <td></td>
                        <td class="num">{{ $money($rows->sum(fn ($row) => $row['usage']['amount'])) }}</td>
                        <td class="num">{{ $money($rows->sum(fn ($row) => $row['usage']['amount'] - $row['usage']['cost'])) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="hint measure">Counted: every request made for a company's work, retries and repairs included. Not counted: your tries from the routing and account pages, and platform work. The same calls as Usage and cost, under AI.</p>
    @endif
</section>

<form class="card form-card stack" method="post" action="{{ route('platform.billing.settings') }}" novalidate aria-labelledby="settings">
    @csrf
    @method('put')
    <h2 id="settings">Billing settings</h2>
    @if ($errors->any())
        <p class="alert alert-error" role="alert"><x-icon name="alert-circle" /><span>Check the fields marked below.</span></p>
    @endif
    <div class="form-row">
        <x-field name="margin_percent" label="Default margin (%)" type="number" :value="number_format($settings['margin_percent'], 2, '.', '')" :required="true"
            min="{{ \App\Billing\Pricing::MIN_MARGIN }}" max="{{ \App\Billing\Pricing::MAX_MARGIN }}" step="0.01" inputmode="decimal"
            hint="Added on top of the cost. A contract can set its own margin, which wins for the days it covers." />
        <x-field name="due_days" label="Days to pay" type="number" :value="$settings['due_days']" :required="true"
            min="0" max="{{ \App\Billing\Invoices::MAX_DUE_DAYS }}" step="1" inputmode="numeric" hint="The due date is the issue date plus these days." />
        <x-field name="invoice_prefix" label="Invoice number prefix" :value="$settings['invoice_prefix']" :required="true" maxlength="12"
            hint="Capital letters or digits. Numbers look like {{ $settings['invoice_prefix'] }}-{{ now()->format('Y') }}-0001." autocomplete="off" />
    </div>
    <x-field name="issuer" label="Issuer details" type="textarea" :value="$settings['issuer']" maxlength="1000"
        hint="Your business name, address, email and tax number, as printed at the top of each invoice." />
    <x-field name="payment_note" label="How to pay" type="textarea" :value="$settings['payment_note']" maxlength="1000"
        hint="Bank details or other payment instructions, printed under the lines." />
    <p class="hint">Invoices already issued keep the settings of their day. Every change is in the platform activity log.</p>
    <div class="form-actions"><button type="submit" class="btn"><x-icon name="check" />Save settings</button></div>
</form>
@endsection
