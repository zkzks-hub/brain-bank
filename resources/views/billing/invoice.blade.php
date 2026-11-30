{{--
    One invoice, made for paper (docs/BILLING.md): who issues it, who it is for, the month, one line
    per kind of work at the company's price, the total, the due date and how to pay. Frozen when issued.
    Light on screen and in print; the browser's Print saves it as a PDF.
    The company's CEOs and the Super Admin inside it ($platform false), or the Super Admin on the
    platform ($platform true), who also gets the cost, the margin and the paid and cancel forms (never printed).
--}}
@extends('layout')

@section('title', 'Invoice '.$invoice->number)

@section('body')
@php
    $money = fn ($value) => '$'.number_format((float) $value, 2);
    $runs = (int) $invoice->lines->sum('runs');
@endphp
<div class="report-bar no-print">
    <a class="back-link" href="{{ $back }}"><x-icon name="arrow-left" />{{ $backLabel }}</a>
    <span class="cluster">
        <span class="hint">To print it or save it as a PDF, use your browser's Print (Ctrl+P, or Cmd+P on a Mac).</span>
        <a class="btn btn-secondary btn-sm" href="{{ $platform ? route('platform.billing.invoices.csv', [$invoice->tenant_id, $invoice->id]) : route('usage.invoices.csv', $invoice->id) }}"><x-icon name="download" />CSV<span class="visually-hidden"> of invoice {{ $invoice->number }}</span></a>
    </span>
</div>
@if (session('status'))
    <p class="alert alert-success report-note no-print" role="status"><x-icon name="check-circle" /><span>{{ session('status') }}</span></p>
@endif
@if ($errors->any())
    <p class="alert alert-error report-note no-print" role="alert"><x-icon name="alert-circle" /><span>{{ $errors->first() }}</span></p>
@endif

<main id="main" class="report stack">
    <header class="report-head invoice-head">
        <div class="stack-sm">
            <x-brand />
            @if ($invoice->issuer)
                <p class="invoice-address">{{ $invoice->issuer }}</p>
            @endif
        </div>
        <div class="stack-xs invoice-title">
            <p class="eyebrow">Invoice</p>
            <h1>{{ $invoice->number }}</h1>
            <p>@include('billing._status', ['invoice' => $invoice])</p>
        </div>
    </header>

    @if ($invoice->status === 'void')
        <p class="alert alert-error" role="note"><x-icon name="alert-circle" /><span><strong>Cancelled on {{ $invoice->voided_at?->format('j M Y') }}.</strong> {{ $invoice->void_reason }} Nothing is owed on it.</span></p>
    @endif

    <section class="report-section" aria-labelledby="i-details">
        <h2 id="i-details" class="visually-hidden">Details</h2>
        <dl class="report-facts">
            <div><dt>Billed to</dt><dd>{{ $invoice->company_name }}</dd></div>
            <div><dt>Usage month</dt><dd>{{ $invoice->monthLabel() }} <span class="muted">(UTC)</span></dd></div>
            <div><dt>Issued on</dt><dd><time datetime="{{ $invoice->issued_on->format('Y-m-d') }}">{{ $invoice->issued_on->format('j M Y') }}</time></dd></div>
            @if ($invoice->due_on)
                <div><dt>Due on</dt><dd><time datetime="{{ $invoice->due_on->format('Y-m-d') }}">{{ $invoice->due_on->format('j M Y') }}</time></dd></div>
            @endif
            @if ($invoice->status === 'paid')
                <div><dt>Paid on</dt><dd>{{ $invoice->paid_on?->format('j M Y') }}{{ $invoice->paid_ref ? ' · '.$invoice->paid_ref : '' }}</dd></div>
            @endif
        </dl>
    </section>

    <section class="report-section stack-sm" aria-labelledby="i-lines">
        <h2 id="i-lines">Usage</h2>
        <div class="table-wrap">
            <table class="table invoice-lines">
                <caption class="visually-hidden">Usage in {{ $invoice->monthLabel() }}, one line per kind of work</caption>
                <thead>
                    <tr>
                        <th scope="col">Work</th>
                        <th scope="col" class="num">Tasks</th>
                        @if ($platform)<th scope="col" class="num no-print">Cost</th>@endif
                        <th scope="col" class="num">Amount ({{ $invoice->currency }})</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->lines as $line)
                        <tr>
                            <th scope="row">{{ $line->label }}</th>
                            <td class="num">{{ number_format($line->runs) }}</td>
                            @if ($platform)<td class="num no-print">${{ number_format((float) $line->cost, 4) }}</td>@endif
                            <td class="num">{{ $money($line->amount) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        <td class="num">{{ number_format($runs) }}</td>
                        @if ($platform)<td class="num no-print">${{ number_format((float) $invoice->cost, 4) }}</td>@endif
                        <td class="num"><strong>{{ $money($invoice->amount) }}</strong></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="hint">A task is one piece of work done for {{ $invoice->company_name }}, such as reading one source file or answering one question. Each line is rounded to the cent.</p>
    </section>

    @if ($invoice->payment_note && $invoice->status !== 'void')
        <section class="report-section stack-sm" aria-labelledby="i-pay">
            <h2 id="i-pay">How to pay</h2>
            <p class="invoice-address">{{ $invoice->payment_note }}</p>
        </section>
    @endif

    <footer class="report-foot hint">Invoice {{ $invoice->number }} from {{ config('app.name') }}. Questions about it: reply to the person who sent it.</footer>
</main>

@if ($platform)
    <section class="report no-print stack" aria-labelledby="i-admin">
        <h2 id="i-admin">For you only</h2>
        <p class="muted">Not on the printed invoice and never shown to {{ $invoice->company_name }}.</p>
        <dl class="report-facts">
            <div><dt>Cost of the work</dt><dd>${{ number_format((float) $invoice->cost, 4) }}</dd></div>
            <div><dt>Margin</dt><dd>{{ $invoice->margin_percent !== null ? \App\Billing\Pricing::label((float) $invoice->margin_percent) : 'More than one in the month' }} · profit {{ $money((float) $invoice->amount - (float) $invoice->cost) }}</dd></div>
            <div><dt>Issued by</dt><dd>{{ $invoice->issuedBy?->name ?? 'A former Super Admin' }}</dd></div>
        </dl>

        @if ($invoice->status === 'issued')
            <div class="invoice-actions">
                <form class="card stack-sm" method="post" action="{{ route('platform.billing.invoices.paid', [$invoice->tenant_id, $invoice->id]) }}" novalidate>
                    @csrf
                    <h3>Mark paid</h3>
                    <x-field name="paid_on" label="Paid on" type="date" :value="today()->format('Y-m-d')" :required="true"
                        min="{{ $invoice->issued_on->format('Y-m-d') }}" max="{{ today()->format('Y-m-d') }}" />
                    <x-field name="paid_ref" label="Payment reference" maxlength="120" hint="For example the bank transfer number." autocomplete="off" />
                    <div class="form-actions"><button type="submit" class="btn"><x-icon name="check" />Mark paid</button></div>
                </form>
                <form class="card stack-sm" method="post" action="{{ route('platform.billing.invoices.void', [$invoice->tenant_id, $invoice->id]) }}" novalidate>
                    @csrf
                    <h3>Cancel the invoice</h3>
                    <x-field name="void_reason" label="Why" type="textarea" maxlength="500" :required="true"
                        hint="{{ $invoice->company_name }}'s CEOs see this. The number is kept; you can then issue a new invoice for {{ $invoice->monthLabel() }}." />
                    <div class="form-actions"><button type="submit" class="btn btn-danger"><x-icon name="x" />Cancel invoice {{ $invoice->number }}</button></div>
                </form>
            </div>
        @endif
    </section>
@endif
@endsection
