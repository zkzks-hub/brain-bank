<?php

namespace App\Billing;

use App\Models\ActivityEntry;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monthly invoices (docs/BILLING.md). The Super Admin issues one for a month
 * that has ended; it copies the month's lines at the company's price and the
 * billing settings of the day, and never changes after that except its status.
 * Payment is offline: the Super Admin marks it paid, or cancels it with a
 * reason (the number is kept and never reused; the month can then be issued again).
 */
final class Invoices
{
    /** The billing settings and their defaults. */
    public const SETTINGS = [
        'billing.margin_percent' => Pricing::DEFAULT_MARGIN,
        'billing.invoice_prefix' => 'BB',
        'billing.due_days' => 14,
        'billing.issuer' => '',
        'billing.payment_note' => '',
    ];

    public const MAX_DUE_DAYS = 120;

    /** @return array{margin_percent: float, invoice_prefix: string, due_days: int, issuer: string, payment_note: string} */
    public static function settings(): array
    {
        $value = fn (string $key) => Setting::get($key, self::SETTINGS[$key]);

        return [
            'margin_percent' => Pricing::platformMargin(),
            'invoice_prefix' => (string) $value('billing.invoice_prefix'),
            'due_days' => (int) $value('billing.due_days'),
            'issuer' => (string) $value('billing.issuer'),
            'payment_note' => (string) $value('billing.payment_note'),
        ];
    }

    /** The invoice of $company for $month that is not cancelled, if any. */
    public static function current(Tenant $company, string $month): ?Invoice
    {
        return Invoice::query()->where('tenant_id', $company->id)->where('month', $month)->where('status', '!=', 'void')->first();
    }

    public static function issue(Tenant $company, CarbonImmutable $month, User $by): Invoice
    {
        if (! Usage::closed($month)) {
            throw ValidationException::withMessages(['month' => 'An invoice is made once the month has ended. '.$month->format('F Y').' is still running.']);
        }

        return DB::transaction(function () use ($company, $month, $by) {
            // One issue at a time per company, so two presses never make two invoices for one month.
            Tenant::query()->whereKey($company->id)->lockForUpdate()->first();
            if ($existing = self::current($company, $month->format('Y-m'))) {
                throw ValidationException::withMessages(['month' => $month->format('F Y').' already has invoice '.$existing->number.'. Cancel it first to issue a new one.']);
            }

            $usage = Usage::month($company, $month);
            if ($usage['amount'] <= 0) {
                throw ValidationException::withMessages(['month' => 'Nothing to invoice: '.$company->name.' has no paid usage in '.$month->format('F Y').'.']);
            }

            $settings = self::settings();
            $today = CarbonImmutable::today();
            $invoice = Invoice::create([
                'tenant_id' => $company->id,
                'number' => self::nextNumber($settings['invoice_prefix'], $today),
                'month' => $month->format('Y-m'),
                'status' => 'issued',
                'currency' => 'USD',
                'cost' => $usage['cost'],
                'amount' => $usage['amount'],
                'margin_percent' => count($usage['margins']) === 1 ? $usage['margins'][0] : null,
                'company_name' => $company->name,
                'issuer' => $settings['issuer'] !== '' ? $settings['issuer'] : null,
                'payment_note' => $settings['payment_note'] !== '' ? $settings['payment_note'] : null,
                'issued_on' => $today,
                'due_on' => $today->addDays($settings['due_days']),
                'issued_by' => $by->id,
            ]);
            foreach ($usage['lines'] as $i => $line) {
                $invoice->lines()->create(['tenant_id' => $company->id, 'position' => $i + 1] + $line);
            }
            ActivityEntry::record('invoice.issued', $company, $invoice, after: [
                'number' => $invoice->number, 'month' => $invoice->month, 'amount' => (string) $invoice->amount,
            ], actor: $by);

            return $invoice;
        });
    }

    public static function markPaid(Invoice $invoice, string $paidOn, ?string $reference, User $by): void
    {
        DB::transaction(function () use ($invoice, $paidOn, $reference, $by) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'issued') {
                throw ValidationException::withMessages(['paid_on' => 'Only an invoice that is not paid yet can be marked paid.']);
            }
            $locked->update(['status' => 'paid', 'paid_on' => $paidOn, 'paid_ref' => $reference, 'paid_by' => $by->id]);
            ActivityEntry::record('invoice.paid', $locked->tenant, $locked, ['status' => 'issued'],
                ['status' => 'paid', 'number' => $locked->number, 'paid_on' => $paidOn, 'paid_ref' => $reference], actor: $by);
            $invoice->setRawAttributes($locked->getAttributes(), true);
        });
    }

    public static function void(Invoice $invoice, string $reason, User $by): void
    {
        DB::transaction(function () use ($invoice, $reason, $by) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'issued') {
                throw ValidationException::withMessages(['void_reason' => $locked->status === 'paid'
                    ? 'A paid invoice cannot be cancelled.' : 'This invoice is already cancelled.']);
            }
            $locked->update(['status' => 'void', 'voided_at' => now(), 'void_reason' => $reason, 'voided_by' => $by->id]);
            ActivityEntry::record('invoice.voided', $locked->tenant, $locked, ['status' => 'issued'],
                ['status' => 'void', 'number' => $locked->number, 'reason' => $reason], actor: $by);
            $invoice->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /**
     * PREFIX-YYYY-0001: numbered per calendar year of issue, across the platform. The counter is a
     * settings row read under a lock, so numbers never repeat, even when two invoices are issued at once.
     */
    private static function nextNumber(string $prefix, CarbonImmutable $today): string
    {
        $key = 'billing.invoice_seq.'.$today->format('Y');
        DB::table('settings')->insertOrIgnore(['key' => $key, 'value' => json_encode(0), 'updated_at' => now()]);
        $last = (int) json_decode((string) DB::table('settings')->where('key', $key)->lockForUpdate()->value('value'));
        do {
            $number = $prefix.'-'.$today->format('Y').'-'.str_pad((string) ++$last, 4, '0', STR_PAD_LEFT);
        } while (Invoice::query()->where('number', $number)->exists()); // a prefix changed back and forth
        DB::table('settings')->where('key', $key)->update(['value' => json_encode($last), 'updated_at' => now()]);

        return $number;
    }

    /** The invoice as a spreadsheet: its lines and total, the price only. */
    public static function csv(Invoice $invoice): StreamedResponse
    {
        $invoice->loadMissing('lines');

        return response()->streamDownload(function () use ($invoice) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // so spreadsheet apps read UTF-8 names correctly
            $row = fn (array $cells) => fputcsv($out, array_map(self::cell(...), $cells), escape: '');
            $row(['invoice', 'company', 'month', 'issued_on', 'due_on', 'status', 'work', 'tasks', 'amount_'.strtolower($invoice->currency)]);
            foreach ($invoice->lines as $line) {
                $row([$invoice->number, $invoice->company_name, $invoice->month, $invoice->issued_on->format('Y-m-d'), $invoice->due_on?->format('Y-m-d'),
                    $invoice->status, $line->label, $line->runs, number_format((float) $line->amount, 2, '.', '')]);
            }
            $row([$invoice->number, $invoice->company_name, $invoice->month, $invoice->issued_on->format('Y-m-d'), $invoice->due_on?->format('Y-m-d'),
                $invoice->status, 'Total', $invoice->lines->sum('runs'), number_format((float) $invoice->amount, 2, '.', '')]);
            fclose($out);
        }, 'invoice-'.$invoice->number.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** A spreadsheet must not read a value as a formula. */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
