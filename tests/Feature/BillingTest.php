<?php

namespace Tests\Feature;

use App\Billing\Invoices;
use App\Billing\Pricing;
use App\Billing\Usage;
use App\Models\ActivityEntry;
use App\Models\AiCall;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\Invoice;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Usage at the company's price and monthly invoices (docs/BILLING.md). */
class BillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-10 12:00:00', 'UTC'));
        Setting::forget();
    }

    private function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
    }

    /** A company whose only contract runs all of November and on, with no margin of its own. */
    private function billedCompany(string $name = 'Acme Sensors', ?float $margin = null): Tenant
    {
        return $this->company($name, ['starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'margin_percent' => $margin]);
    }

    private function spend(?Tenant $company, string $when, float $cost, array $extra = []): AiCall
    {
        return AiCall::create($extra + [
            'tenant_id' => $company?->id, 'run' => (string) Str::uuid(), 'attempt' => 1, 'task' => 'extract_statements',
            'prompt_version' => 'v2', 'route' => 'main', 'step' => 'first', 'outcome' => 'ok', 'cost' => $cost,
            'input_tokens' => 1000, 'output_tokens' => 200, 'created_at' => CarbonImmutable::parse($when, 'UTC'),
        ]);
    }

    public function test_the_price_is_the_cost_plus_the_margin_of_each_day(): void
    {
        $company = $this->company('Acme Sensors', null);
        $company->subscriptions()->create(['plan' => 'Pilot', 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-15', 'status' => 'ended', 'margin_percent' => 10]);
        $company->subscriptions()->create(['plan' => 'Standard', 'starts_on' => '2026-11-16', 'ends_on' => null, 'status' => 'active']);
        $other = $this->billedCompany('Other Co');
        $person = $this->member($company);

        $this->spend($company, '2026-11-10 09:00', 1.00, ['user_id' => $person->id]);       // pilot contract: 10 %
        $this->spend($company, '2026-11-20 09:00', 2.00, ['task' => 'chat_answer']);        // no own margin: platform 20 %
        $this->spend($company, '2026-11-20 10:00', 0.0, ['outcome' => 'blocked']);          // nothing spent: not a task
        $this->spend($company, '2026-11-21 10:00', 5.00, ['tried_by' => $this->admin()->id]); // a Super Admin's try
        $this->spend(null, '2026-11-21 11:00', 7.00);                                       // platform work
        $this->spend($other, '2026-11-21 12:00', 9.00);                                     // another company
        $this->spend($company, '2026-12-01 00:00', 4.00);                                   // the next month
        $this->spend($company, '2026-10-31 23:59:59', 4.00);                                // the month before

        $usage = Usage::month($company, CarbonImmutable::parse('2026-11-01', 'UTC'));

        $this->assertSame(3.0, $usage['cost']);
        $this->assertSame(3.5, $usage['amount']); // 1.10 + 2.40
        $this->assertSame(2, $usage['runs']);
        $this->assertSame([10.0, 20.0], $usage['margins']);
        $this->assertSame(['Answers in Ask', 'Reading product sources'], array_column($usage['lines'], 'label'));
        $this->assertSame([2.4, 1.1], array_column($usage['lines'], 'amount'));
        $this->assertSame(['Automatic work', $person->name], array_column($usage['people'], 'name'));

        // The platform default can change; a contract's own margin wins over it.
        Setting::put('billing.margin_percent', 30);
        $this->assertSame(3.7, Usage::month($company, CarbonImmutable::parse('2026-11-01', 'UTC'))['amount']); // 1.10 + 2.60
        $this->assertEqualsWithDelta(1.3, Pricing::price($company, 1.0), 1e-9);
        $this->assertSame('12.5 %', Pricing::label(12.5));
        $this->assertSame('0 %', Pricing::label(0));
    }

    public function test_ceos_see_the_price_only_and_nobody_else_sees_the_page(): void
    {
        $company = $this->billedCompany();
        $provider = AiProvider::create(['name' => 'Secret Provider', 'kind' => 'openai_compatible', 'base_url' => 'https://api.example.com', 'options' => []]);
        $model = AiModel::create(['ai_provider_id' => $provider->id, 'model' => 'secret-model-9', 'label' => 'Secret Model Nine',
            'input_price' => 1, 'output_price' => 1, 'max_output_tokens' => 1000, 'effort' => []]);
        $this->spend($company, '2026-11-20 09:00', 1.2345, ['ai_provider_id' => $provider->id, 'ai_model_id' => $model->id, 'model' => 'secret-model-9']);
        $ceo = $this->ceo($company);

        $page = $this->actingAs($ceo)->get(route('usage', ['month' => '2026-11']))->assertOk();
        $page->assertSee('$1.48')->assertSee('Reading product sources')->assertSee('Not issued yet');
        foreach (['1.2345', '1.23', 'Secret Provider', 'Secret Model Nine', 'secret-model-9', 'Extract statements', 'margin', 'cost'] as $hidden) {
            $page->assertDontSee($hidden);
        }
        $this->actingAs($ceo)->get('/')->assertSee('href="'.route('usage').'"', false);

        // This month so far, and a bad or future month falls back to it.
        $this->actingAs($ceo)->get(route('usage'))->assertOk()->assertSee('Usage so far this month')->assertSee('No usage in December 2026');
        $this->actingAs($ceo)->get(route('usage', ['month' => '2027-01']))->assertOk()->assertSee('December 2026');
        $this->actingAs($ceo)->get(route('usage', ['month' => 'x']))->assertOk()->assertSee('December 2026');

        $member = $this->member($company);
        $this->actingAs($member)->get(route('usage'))->assertNotFound();
        $this->actingAs($member)->get('/')->assertDontSee('href="'.route('usage').'"', false);
        $this->actingAs($ceo)->get(route('platform.billing'))->assertNotFound();
        $this->actingAs($ceo)->get(route('platform.billing.show', $company))->assertNotFound();
    }

    public function test_the_super_admin_issues_one_frozen_invoice_per_ended_month(): void
    {
        $company = $this->billedCompany();
        $this->spend($company, '2026-11-03 09:00', 1.00);
        $this->spend($company, '2026-11-04 09:00', 0.5, ['task' => 'answer']);
        $this->spend($company, '2026-12-02 09:00', 3.00);
        $admin = $this->admin();

        $this->actingAs($admin)->get(route('platform.billing'))->assertOk()->assertSee('Acme Sensors')->assertSee('$1.80')->assertSee('$0.30')->assertSee('Not issued');
        $this->actingAs($admin)->get(route('platform.billing.show', [$company, 'month' => '2026-11']))->assertOk()->assertSee('Issue invoice for $1.80');

        // The running month cannot be invoiced; nor can a made-up month.
        $this->actingAs($admin)->post(route('platform.billing.issue', $company), ['month' => '2026-12'])->assertSessionHasErrors('month');
        $this->actingAs($admin)->post(route('platform.billing.issue', $company), ['month' => '2026-13'])->assertSessionHasErrors('month');
        $this->assertSame(0, Invoice::count());

        $this->actingAs($admin)->post(route('platform.billing.issue', $company), ['month' => '2026-11'])->assertRedirect();
        $invoice = Invoice::query()->with('lines')->sole();
        $this->assertSame('BB-2026-0001', $invoice->number);
        $this->assertSame(['issued', '1.80', '1.500000', '20.00', '2026-12-24'], [$invoice->status, $invoice->amount, $invoice->cost, $invoice->margin_percent, $invoice->due_on->format('Y-m-d')]);
        $this->assertSame(['Reading product sources', 'Answering questions'], $invoice->lines->pluck('label')->all());
        $this->assertSame('1.80', number_format($invoice->lines->sum('amount'), 2));
        $this->assertSame(['number' => 'BB-2026-0001', 'month' => '2026-11', 'amount' => '1.80'], ActivityEntry::query()->where('action', 'invoice.issued')->sole()->after);

        // One per month: a second press is refused.
        $this->actingAs($admin)->post(route('platform.billing.issue', $company), ['month' => '2026-11'])->assertSessionHasErrors('month');
        $this->assertSame(1, Invoice::count());

        // Frozen: a new margin or name changes the month's usage, not the invoice.
        Setting::put('billing.margin_percent', 50);
        $company->update(['name' => 'Acme Renamed']);
        $sheet = $this->actingAs($admin)->get(route('platform.billing.invoices.show', [$company, $invoice->id]))->assertOk();
        $sheet->assertSee('BB-2026-0001')->assertSee('Acme Sensors')->assertSee('$1.80')->assertSee('For you only')->assertSee('Mark paid')->assertSee($admin->name);

        // The company's CEO sees it on Usage, prints it and downloads it, without the cost.
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('usage', ['month' => '2026-11']))->assertOk()->assertSee('BB-2026-0001')->assertSee('Not paid yet');
        $print = $this->actingAs($ceo)->get(route('usage.invoices.show', $invoice->id))->assertOk();
        $print->assertSee('$1.80')->assertSee('Due on')->assertDontSee('For you only')->assertDontSee('1.5000')->assertDontSee('Mark paid');
        $csv = $this->actingAs($ceo)->get(route('usage.invoices.csv', $invoice->id))->assertOk()->streamedContent();
        $this->assertStringContainsString('BB-2026-0001,"Acme Sensors",2026-11,2026-12-10,2026-12-24,issued,Total,2,1.80', $csv);
        $this->assertStringNotContainsString('1.5', $csv);

        // Another company's CEO cannot open it.
        $stranger = $this->ceo($this->billedCompany('Other Co'));
        $this->actingAs($stranger)->get(route('usage.invoices.show', $invoice->id))->assertNotFound();
        $this->actingAs($stranger)->get(route('usage.invoices.csv', $invoice->id))->assertNotFound();
        $this->actingAs($admin)->get(route('platform.billing.invoices.show', [Tenant::where('name', 'Other Co')->sole(), $invoice->id]))->assertNotFound();
    }

    public function test_cancelling_keeps_the_number_and_paid_invoices_stay(): void
    {
        $company = $this->billedCompany();
        $this->spend($company, '2026-11-03 09:00', 1.00);
        $admin = $this->admin();
        $first = Invoices::issue($company, CarbonImmutable::parse('2026-11-01', 'UTC'), $admin);

        $this->actingAs($admin)->post(route('platform.billing.invoices.void', [$company, $first->id]), ['void_reason' => 'no'])->assertSessionHasErrors('void_reason');
        $this->actingAs($admin)->post(route('platform.billing.invoices.void', [$company, $first->id]), ['void_reason' => 'Wrong company name on it.'])->assertRedirect();
        $this->assertSame('void', $first->fresh()->status);
        $this->actingAs($this->ceo($company))->get(route('usage.invoices.show', $first->id))->assertOk()->assertSee('Cancelled')->assertSee('Wrong company name on it.');

        $second = Invoices::issue($company, CarbonImmutable::parse('2026-11-01', 'UTC'), $admin);
        $this->assertSame('BB-2026-0002', $second->number);

        $this->actingAs($admin)->post(route('platform.billing.invoices.paid', [$company, $second->id]), ['paid_on' => '2026-12-11'])->assertSessionHasErrors('paid_on'); // tomorrow
        $this->actingAs($admin)->post(route('platform.billing.invoices.paid', [$company, $second->id]), ['paid_on' => '2026-12-09'])->assertSessionHasErrors('paid_on'); // before it was issued
        $this->actingAs($admin)->post(route('platform.billing.invoices.paid', [$company, $second->id]), ['paid_on' => '2026-12-10', 'paid_ref' => 'TRX-881'])->assertRedirect();
        $second->refresh();
        $this->assertSame(['paid', '2026-12-10', 'TRX-881'], [$second->status, $second->paid_on->format('Y-m-d'), $second->paid_ref]);

        $this->actingAs($admin)->post(route('platform.billing.invoices.void', [$company, $second->id]), ['void_reason' => 'Changed my mind.'])->assertSessionHasErrors('void_reason');
        $this->actingAs($admin)->post(route('platform.billing.invoices.paid', [$company, $second->id]), ['paid_on' => '2026-12-10'])->assertSessionHasErrors('paid_on');
        $this->assertSame('paid', $second->fresh()->status);
        $this->assertSame(['invoice.issued', 'invoice.voided', 'invoice.issued', 'invoice.paid'],
            ActivityEntry::query()->where('tenant_id', $company->id)->where('action', 'like', 'invoice.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_month_without_paid_usage_has_nothing_to_invoice(): void
    {
        $company = $this->billedCompany();
        $this->spend($company, '2026-11-03 09:00', 0.0, ['outcome' => 'blocked']);

        $this->actingAs($this->admin())->post(route('platform.billing.issue', $company), ['month' => '2026-11'])
            ->assertSessionHasErrors(['month' => 'Nothing to invoice: Acme Sensors has no paid usage in November 2026.']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_billing_settings_are_checked_logged_and_copied_into_new_invoices(): void
    {
        $admin = $this->admin();
        $form = ['margin_percent' => '25', 'invoice_prefix' => 'RC', 'due_days' => '30', 'issuer' => "Brain Bank\nCairo", 'payment_note' => 'Bank transfer to IBAN EG00 1234.'];

        foreach (['margin_percent' => ['-1', '501', '10.555', 'abc'], 'invoice_prefix' => ['rc', 'R-C', ''], 'due_days' => ['121', '-1', '1.5']] as $field => $bad) {
            foreach ($bad as $value) {
                $this->actingAs($admin)->put(route('platform.billing.settings'), [$field => $value] + $form)->assertSessionHasErrors($field);
            }
        }
        $this->actingAs($admin)->put(route('platform.billing.settings'), $form)->assertRedirect();
        $this->assertSame(25.0, Pricing::platformMargin());
        $entry = ActivityEntry::query()->where('action', 'billing.settings_changed')->sole();
        $this->assertNull($entry->tenant_id);
        $this->assertEquals(['margin_percent' => 20, 'invoice_prefix' => 'BB', 'due_days' => 14, 'issuer' => '', 'payment_note' => ''], $entry->before);
        $this->actingAs($admin)->put(route('platform.billing.settings'), $form)->assertSessionHas('status', 'Nothing changed.');

        $company = $this->billedCompany();
        $this->spend($company, '2026-11-03 09:00', 2.00);
        $invoice = Invoices::issue($company, CarbonImmutable::parse('2026-11-01', 'UTC'), $admin);
        $this->assertSame(['RC-2026-0001', '2.50', '2027-01-09', "Brain Bank\nCairo", 'Bank transfer to IBAN EG00 1234.'],
            [$invoice->number, $invoice->amount, $invoice->due_on->format('Y-m-d'), $invoice->issuer, $invoice->payment_note]);
        $this->actingAs($this->ceo($company))->get(route('usage.invoices.show', $invoice->id))->assertOk()->assertSee('How to pay')->assertSee('IBAN EG00 1234');

        $this->actingAs($this->member($company))->put(route('platform.billing.settings'), $form)->assertNotFound();
    }

    public function test_a_contract_margin_is_kept_out_of_the_company_log(): void
    {
        $company = $this->billedCompany();
        $contract = $company->subscriptions()->sole();
        $admin = $this->admin();
        $form = ['plan' => 'Standard', 'starts_on' => '2026-11-01', 'ends_on' => '2027-10-31', 'status' => 'active'];

        $this->actingAs($admin)->put(route('platform.contracts.update', [$company, $contract]), $form + ['margin_percent' => '600'])->assertSessionHasErrors('margin_percent');
        $this->actingAs($admin)->put(route('platform.contracts.update', [$company, $contract]), $form + ['margin_percent' => '35'])->assertSessionHas('status', 'Contract saved.');
        $this->assertSame('35.00', $contract->fresh()->margin_percent);
        $this->assertSame(0, ActivityEntry::query()->where('tenant_id', $company->id)->where('action', 'contract.updated')->count());
        $entry = ActivityEntry::query()->where('action', 'billing.contract_margin_changed')->sole();
        $this->assertNull($entry->tenant_id);
        $this->assertSame(['platform default', '35 %'], [$entry->before['margin'], $entry->after['margin']]);

        // Back to the default, with another change: the company's log gets the other change only.
        $this->actingAs($admin)->put(route('platform.contracts.update', [$company, $contract]), ['plan' => 'Gold', 'margin_percent' => ''] + $form)->assertRedirect();
        $this->assertNull($contract->fresh()->margin_percent);
        $logged = ActivityEntry::query()->where('tenant_id', $company->id)->where('action', 'contract.updated')->sole();
        $this->assertSame(['plan' => 'Gold'], $logged->after);

        $this->spend($company, '2026-11-03 09:00', 1.00);
        $this->actingAs($admin)->get(route('platform.billing.show', [$company, 'month' => '2026-11']))->assertOk()->assertSee('Margin 20 %, the platform default');
    }

    public function test_spreadsheet_cells_never_start_a_formula(): void
    {
        $company = $this->billedCompany('=HYPERLINK("http://x.test")');
        $this->spend($company, '2026-11-03 09:00', 1.00);
        $invoice = Invoices::issue($company, CarbonImmutable::parse('2026-11-01', 'UTC'), $this->admin());

        $csv = $this->actingAs($this->admin())->get(route('platform.billing.invoices.csv', [$company, $invoice->id]))->assertOk()->streamedContent();
        $this->assertStringContainsString('"\'=HYPERLINK(""http://x.test"")"', $csv);
    }

    public function test_the_super_admin_inside_a_company_sees_its_usage_page(): void
    {
        $company = $this->billedCompany();
        $this->spend($company, '2026-11-03 09:00', 1.00);

        $this->actingAs($this->admin())->withSession([Workspace::SESSION_KEY => $company->id])
            ->get(route('usage', ['month' => '2026-11']))->assertOk()->assertSee('$1.20');
        $this->flushSession();
        $this->actingAs($this->admin())->get(route('usage'))->assertNotFound(); // on the platform, no company
    }
}
