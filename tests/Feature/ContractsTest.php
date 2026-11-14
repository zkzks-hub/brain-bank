<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContractsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->superAdmin()->create());
    }

    private function fields(array $overrides = []): array
    {
        return $overrides + ['plan' => 'Standard', 'starts_on' => today()->format('Y-m-d'), 'ends_on' => '', 'status' => 'active', 'contract_ref' => '', 'notes' => ''];
    }

    public function test_a_renewal_starts_the_day_after_the_current_contract_ends(): void
    {
        $company = $this->company('Acme Sensors', ['ends_on' => today()->addMonth()]);

        $this->get(route('platform.contracts.create', $company))
            ->assertOk()
            ->assertSee('value="'.today()->addMonth()->addDay()->format('Y-m-d').'"', false);

        $this->post(route('platform.contracts.store', $company), $this->fields([
            'starts_on' => today()->addMonth()->addDay()->format('Y-m-d'), 'ends_on' => today()->addYear()->format('Y-m-d'),
        ]))->assertRedirect(route('platform.companies.show', $company));

        $this->assertSame(2, $company->subscriptions()->count());
        $this->assertSame('contract.created', ActivityEntry::latest('id')->first()->action);
    }

    public function test_contracts_that_overlap_are_refused_unless_one_is_ended(): void
    {
        $company = $this->company('Acme Sensors', ['ends_on' => today()->addMonth()]);

        $this->post(route('platform.contracts.store', $company), $this->fields(['starts_on' => today()->addWeek()->format('Y-m-d')]))
            ->assertSessionHasErrors(['starts_on' => 'These dates overlap the Standard contract from '.today()->subMonth()->format('j M Y').' to '.today()->addMonth()->format('j M Y').'. End that contract first, or pick dates after it.']);
        $this->post(route('platform.contracts.store', $company), $this->fields(['starts_on' => today()->subYear()->format('Y-m-d')]))
            ->assertSessionHasErrors('starts_on');
        $this->assertSame(1, $company->subscriptions()->count());

        // An ended contract no longer blocks the days it covered.
        $company->subscriptions()->update(['status' => 'ended']);
        $this->post(route('platform.contracts.store', $company), $this->fields(['starts_on' => today()->format('Y-m-d')]))->assertSessionHasNoErrors();
        $this->assertSame(2, $company->subscriptions()->count());
    }

    public function test_suspending_a_contract_cuts_access_and_logs_the_status_change(): void
    {
        $company = $this->company('Acme Sensors');
        $contract = $company->subscriptions()->sole();
        $member = $this->member($company);

        $this->get(route('platform.contracts.edit', [$company, $contract]))->assertOk()->assertSee('value="suspended"', false);
        $this->put(route('platform.contracts.update', [$company, $contract]), $this->fields([
            'starts_on' => $contract->starts_on->format('Y-m-d'), 'ends_on' => $contract->ends_on->format('Y-m-d'),
            'status' => 'suspended', 'notes' => 'Invoice 42 unpaid.',
        ]))->assertRedirect(route('platform.companies.show', $company));

        $entry = ActivityEntry::where('action', 'contract.updated')->sole();
        $this->assertSame('active', $entry->before['status']);
        $this->assertSame('suspended', $entry->after['status']);
        $this->assertSame('(changed)', $entry->after['notes'], 'the note text stays out of the log');
        $this->assertStringNotContainsString('Invoice 42', json_encode([$entry->before, $entry->after]));

        $this->get(route('platform.companies.show', $company))->assertSee('Suspended')->assertSee('No access today.')->assertSee('changed a contract');
        $this->actingAs($member)->get('/')->assertForbidden()->assertSee('Access to Acme Sensors is paused');
    }

    public function test_the_contract_form_checks_its_fields(): void
    {
        $company = $this->company('Acme Sensors', null);

        $this->post(route('platform.contracts.store', $company), $this->fields(['plan' => '', 'status' => 'paid']))->assertSessionHasErrors(['plan', 'status']);
        $this->post(route('platform.contracts.store', $company), $this->fields(['ends_on' => today()->subDay()->format('Y-m-d')]))->assertSessionHasErrors('ends_on');
        $this->post(route('platform.contracts.store', $company), $this->fields(['notes' => str_repeat('x', 2001)]))->assertSessionHasErrors('notes');
        $this->assertSame(0, $company->subscriptions()->count());
    }

    public function test_the_source_is_always_offline_and_the_external_reference_cannot_be_set(): void
    {
        $company = $this->company('Acme Sensors', null);

        $this->post(route('platform.contracts.store', $company), $this->fields(['source' => 'online', 'external_ref' => 'pay_123']));

        $contract = $company->subscriptions()->sole();
        $this->assertSame('offline', $contract->source);
        $this->assertNull($contract->external_ref);
    }

    public function test_a_contract_is_reached_only_through_its_own_company(): void
    {
        $acme = $this->company('Acme Sensors');
        $other = $this->company('Other Co');
        $contract = $acme->subscriptions()->sole();

        $this->get(route('platform.contracts.edit', [$other, $contract]))->assertNotFound();
        $this->put(route('platform.contracts.update', [$other, $contract]), $this->fields(['status' => 'ended']))->assertNotFound();
        $this->assertSame('active', $contract->fresh()->status);
    }

    public function test_contract_states_follow_status_and_dates(): void
    {
        $today = today();
        $make = fn (array $fields) => new Subscription($fields + ['status' => 'active', 'starts_on' => $today->copy()->subMonth(), 'ends_on' => null]);

        $this->assertSame('active', $make([])->state($today));
        $this->assertSame('active', $make(['ends_on' => $today->copy()->addDays(30)])->state($today));
        $this->assertSame('ending', $make(['ends_on' => $today->copy()->addDays(29)])->state($today));
        $this->assertSame(30, $make(['ends_on' => $today->copy()->addDays(29)])->daysLeft($today));
        $this->assertSame('ending', $make(['ends_on' => $today])->state($today));
        $this->assertSame(1, $make(['ends_on' => $today])->daysLeft($today));
        $this->assertSame('expired', $make(['ends_on' => $today->copy()->subDay()])->state($today));
        $this->assertSame('scheduled', $make(['starts_on' => $today->copy()->addDay()])->state($today));
        $this->assertSame('suspended', $make(['status' => 'suspended'])->state($today));
        $this->assertSame('ended', $make(['status' => 'ended'])->state($today));

        $this->assertTrue($make(['ends_on' => $today])->covers($today), 'the end date is the last day of access');
        $this->assertFalse($make(['starts_on' => $today->copy()->addDay()])->covers($today));
        $this->assertFalse($make(['status' => 'suspended'])->covers($today));

        $open = $make([]);
        $this->assertTrue($open->overlaps($make(['starts_on' => $today->copy()->addYears(5)])), 'no end date runs forever');
        $this->assertFalse($make(['ends_on' => $today])->overlaps($make(['starts_on' => $today->copy()->addDay()])));
    }
}
