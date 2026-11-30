<?php

namespace App\Http\Controllers\Platform;

use App\Billing\Invoices;
use App\Billing\Pricing;
use App\Billing\Usage;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Billing (docs/BILLING.md), Super Admin only: the billing settings (default
 * margin, invoice numbers, due days, issuer details, payment note), every
 * company's month at cost and at its price, the statement of one company and
 * month, and its invoices: issue, mark paid, cancel, print and CSV.
 */
class BillingController extends Controller
{
    public function index(Request $request): View
    {
        $month = Usage::parseMonth($request->query('month')) ?? Usage::thisMonth()->subMonth();
        $invoices = Invoice::query()->where('month', $month->format('Y-m'))->where('status', '!=', 'void')->get()->keyBy('tenant_id');
        $rows = Tenant::query()->with('subscriptions')->orderBy('name')->get()
            ->map(fn (Tenant $company) => ['company' => $company, 'usage' => Usage::month($company, $month), 'invoice' => $invoices->get($company->id)])
            ->filter(fn (array $row) => $row['usage']['cost'] > 0 || $row['invoice'])
            ->values();

        return view('platform.billing.index', [
            'active' => 'billing',
            'month' => $month,
            'closed' => Usage::closed($month),
            'previous' => $month->subMonth(),
            'next' => Usage::closed($month) ? $month->addMonth() : null,
            'rows' => $rows,
            'settings' => Invoices::settings(),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'margin_percent' => ['required', 'numeric', 'min:'.Pricing::MIN_MARGIN, 'max:'.Pricing::MAX_MARGIN, 'decimal:0,2'],
            'invoice_prefix' => ['required', 'string', 'regex:/^[A-Z0-9]{1,12}$/'],
            'due_days' => ['required', 'integer', 'min:0', 'max:'.Invoices::MAX_DUE_DAYS],
            'issuer' => ['nullable', 'string', 'max:1000'],
            'payment_note' => ['nullable', 'string', 'max:1000'],
        ], [
            'margin_percent.*' => 'Type a margin from '.Pricing::label(Pricing::MIN_MARGIN).' to '.Pricing::label(Pricing::MAX_MARGIN).', with at most two decimals.',
            'invoice_prefix.*' => 'Use 1 to 12 capital letters or digits, like BB.',
            'due_days.*' => 'Type a number of days from 0 to '.Invoices::MAX_DUE_DAYS.'.',
            'issuer.max' => 'Keep the issuer details under 1,000 characters.',
            'payment_note.max' => 'Keep the payment note under 1,000 characters.',
        ]);

        $before = Invoices::settings();
        $after = [
            'margin_percent' => round((float) $data['margin_percent'], 2),
            'invoice_prefix' => $data['invoice_prefix'],
            'due_days' => (int) $data['due_days'],
            'issuer' => trim((string) ($data['issuer'] ?? '')),
            'payment_note' => trim((string) ($data['payment_note'] ?? '')),
        ];
        $changed = array_keys(array_filter($after, fn ($value, $key) => $value != $before[$key], ARRAY_FILTER_USE_BOTH));
        if ($changed === []) {
            return back()->with('status', 'Nothing changed.');
        }

        DB::transaction(function () use ($after, $before, $changed) {
            foreach ($changed as $key) {
                Setting::put('billing.'.$key, $after[$key]);
            }
            ActivityEntry::record('billing.settings_changed', null, null, array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));
        });

        return back()->with('status', 'Billing settings saved. Invoices already issued keep what they say.');
    }

    public function show(Request $request, Tenant $company): View
    {
        $month = Usage::parseMonth($request->query('month')) ?? Usage::thisMonth()->subMonth();
        $company->load('subscriptions');
        [$margin, $source] = Pricing::marginOn($company, Usage::closed($month) ? $month->endOfMonth() : CarbonImmutable::today());

        return view('platform.billing.show', [
            'active' => 'billing',
            'company' => $company,
            'month' => $month,
            'closed' => Usage::closed($month),
            'previous' => $month->subMonth(),
            'next' => Usage::closed($month) ? $month->addMonth() : null,
            'usage' => Usage::month($company, $month),
            'margin' => $margin,
            'marginSource' => $source,
            'invoice' => Invoices::current($company, $month->format('Y-m')),
            'history' => Invoice::query()->where('tenant_id', $company->id)->orderByDesc('month')->orderByDesc('id')->paginate(12)->withQueryString(),
        ]);
    }

    public function issue(Request $request, Tenant $company): RedirectResponse
    {
        $month = Usage::parseMonth($request->input('month'));
        if ($month === null) {
            throw ValidationException::withMessages(['month' => 'Pick a month that has started, like '.Usage::thisMonth()->subMonth()->format('Y-m').'.']);
        }
        $invoice = Invoices::issue($company, $month, $request->user());

        return redirect()->route('platform.billing.invoices.show', [$company, $invoice->id])
            ->with('status', 'Invoice '.$invoice->number.' issued. '.$company->name.'\'s CEOs see it on their Usage page.');
    }

    public function invoice(Tenant $company, int $invoice): View
    {
        $record = $this->find($company, $invoice)->load('lines', 'issuedBy:id,name');

        return view('billing.invoice', [
            'invoice' => $record,
            'back' => route('platform.billing.show', [$company, 'month' => $record->month]),
            'backLabel' => 'Back to the statement',
            'platform' => true,
            'forceTheme' => 'light',
        ]);
    }

    public function paid(Request $request, Tenant $company, int $invoice): RedirectResponse
    {
        $record = $this->find($company, $invoice);
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.$record->issued_on->format('Y-m-d')],
            'paid_ref' => ['nullable', 'string', 'max:120'],
        ], [
            'paid_on.*' => 'Pick the day the payment arrived: from the issue date to today.',
            'paid_ref.max' => 'Keep the reference under 120 characters.',
        ]);
        Invoices::markPaid($record, $data['paid_on'], filled($data['paid_ref'] ?? null) ? trim($data['paid_ref']) : null, $request->user());

        return back()->with('status', 'Invoice '.$record->number.' marked paid.');
    }

    public function void(Request $request, Tenant $company, int $invoice): RedirectResponse
    {
        $record = $this->find($company, $invoice);
        $data = $request->validate(['void_reason' => ['required', 'string', 'min:5', 'max:500']], [
            'void_reason.*' => 'Write why it is cancelled, in 5 to 500 characters. '.$company->name.'\'s CEOs see it.',
        ]);
        Invoices::void($record, trim($data['void_reason']), $request->user());

        return back()->with('status', 'Invoice '.$record->number.' cancelled. You can issue a new one for '.$record->monthLabel().'.');
    }

    public function csv(Tenant $company, int $invoice): StreamedResponse
    {
        return Invoices::csv($this->find($company, $invoice));
    }

    private function find(Tenant $company, int $id): Invoice
    {
        return Invoice::query()->where('tenant_id', $company->id)->findOrFail($id);
    }
}
