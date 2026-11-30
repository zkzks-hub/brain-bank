<?php

namespace App\Http\Controllers;

use App\Billing\Invoices;
use App\Billing\Usage;
use App\Models\Invoice;
use App\Models\Tenant;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The company's usage and invoices (docs/BILLING.md), for its CEOs and the
 * Super Admin inside it. Prices only: never what the work cost, nor which
 * provider or model did it. Anyone else gets "not found".
 */
class UsageController extends Controller
{
    public function index(Request $request): View
    {
        $company = $this->billed($request);
        $month = Usage::parseMonth($request->query('month')) ?? Usage::thisMonth();
        $first = $company->created_at ? $company->created_at->toImmutable()->utc()->startOfMonth() : $month;

        return view('usage.index', [
            'active' => 'usage',
            'company' => $company,
            'month' => $month,
            'closed' => Usage::closed($month),
            'previous' => $month->greaterThan($first) ? $month->subMonth() : null,
            'next' => Usage::closed($month) ? $month->addMonth() : null,
            'usage' => Usage::month($company, $month),
            'invoice' => Invoices::current($company, $month->format('Y-m')),
            'invoices' => Invoice::query()->where('tenant_id', $company->id)->orderByDesc('month')->orderByDesc('id')
                ->paginate(12, ['id', 'tenant_id', 'number', 'month', 'status', 'amount', 'currency', 'issued_on', 'due_on', 'paid_on'])->withQueryString(),
        ]);
    }

    public function invoice(Request $request, int $invoice): View
    {
        $record = $this->find($this->billed($request), $invoice)->load('lines');

        return view('billing.invoice', [
            'invoice' => $record,
            'back' => route('usage', ['month' => $record->month]),
            'backLabel' => 'Back to usage',
            'platform' => false,
            'forceTheme' => 'light',
        ]);
    }

    public function csv(Request $request, int $invoice): StreamedResponse
    {
        return Invoices::csv($this->find($this->billed($request), $invoice));
    }

    private function billed(Request $request): Tenant
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && $request->user()->managesPeopleIn($company), 404);

        return $company;
    }

    private function find(Tenant $company, int $id): Invoice
    {
        return Invoice::query()->where('tenant_id', $company->id)->findOrFail($id);
    }
}
