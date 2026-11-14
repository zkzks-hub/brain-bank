<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformCompaniesTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    private function newCompany(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Northwind Tags', 'slug' => '', 'plan' => 'Pilot',
            'starts_on' => today()->format('Y-m-d'), 'ends_on' => today()->addYear()->format('Y-m-d'),
            'contract_ref' => 'C-2026-001', 'notes' => 'Signed on paper.',
        ];
    }

    public function test_guests_go_to_sign_in_and_members_get_not_found_everywhere(): void
    {
        $company = $this->company();
        $contract = $company->subscriptions()->first();

        $this->get('/platform/companies')->assertRedirect('/');
        $this->post('/platform/companies', $this->newCompany())->assertRedirect('/');

        $this->actingAs($this->member($company));
        foreach (['/platform/companies', '/platform/companies/new', "/platform/companies/{$company->id}",
            "/platform/companies/{$company->id}/edit", "/platform/companies/{$company->id}/contracts/new",
            "/platform/companies/{$company->id}/contracts/{$contract->id}/edit"] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/platform/companies', $this->newCompany())->assertNotFound();
        $this->put("/platform/companies/{$company->id}", ['name' => 'Taken over'])->assertNotFound();
        $this->post("/platform/companies/{$company->id}/contracts", [])->assertNotFound();
        $this->put("/platform/companies/{$company->id}/contracts/{$contract->id}", ['status' => 'active'])->assertNotFound();

        $this->assertSame('Acme Sensors', $company->fresh()->name);
        $this->assertDatabaseCount('tenants', 1);
    }

    public function test_an_empty_platform_invites_the_first_company(): void
    {
        $this->actingAs($this->admin())->get('/platform/companies')
            ->assertOk()
            ->assertSee('No companies yet')
            ->assertSee(route('platform.companies.create'), false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('style="', false)
            ->assertDontSee('<script', false);
    }

    public function test_the_super_admin_adds_a_company_with_its_first_contract_and_both_are_logged(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get('/platform/companies/new')->assertOk()->assertSee('First contract')->assertSee('<datalist id="plan-names">', false);

        $response = $this->post('/platform/companies', $this->newCompany());

        $company = Tenant::where('slug', 'northwind-tags')->firstOrFail();
        $response->assertRedirect(route('platform.companies.show', $company));
        $contract = $company->subscriptions()->sole();
        $this->assertSame(['Pilot', 'active', 'offline', 'C-2026-001'], [$contract->plan, $contract->status, $contract->source, $contract->contract_ref]);

        $entries = ActivityEntry::where('tenant_id', $company->id)->orderBy('id')->get();
        $this->assertSame(['company.created', 'contract.created'], $entries->pluck('action')->all());
        $this->assertTrue($entries->every(fn ($entry) => $entry->user_id === $admin->id && $entry->actor === 'person'));
        $this->assertSame('Pilot', $entries[1]->after['plan']);
        $this->assertArrayNotHasKey('notes', $entries[1]->after);

        $this->get(route('platform.companies.show', $company))
            ->assertOk()
            ->assertSee('Company added with its first contract.')
            ->assertSee('Northwind Tags')
            ->assertSee('Active')
            ->assertSee('C-2026-001')
            ->assertSee('Platform Owner')
            ->assertSee('added the company')
            ->assertSee('added a contract')
            ->assertSee('No people in this company yet.')
            ->assertDontSee('style="', false);
    }

    public function test_the_company_form_checks_its_fields(): void
    {
        $this->actingAs($this->admin());
        $this->company('Acme Sensors')->update(['slug' => 'acme']);

        $this->post('/platform/companies', $this->newCompany(['name' => '', 'plan' => '']))->assertSessionHasErrors(['name', 'plan']);
        $this->post('/platform/companies', $this->newCompany(['slug' => 'acme']))->assertSessionHasErrors('slug');
        $this->post('/platform/companies', $this->newCompany(['ends_on' => today()->subDay()->format('Y-m-d')]))->assertSessionHasErrors('ends_on');
        $this->post('/platform/companies', $this->newCompany(['starts_on' => '14/11/2026']))->assertSessionHasErrors('starts_on');

        $this->assertDatabaseCount('tenants', 1);
        $this->assertDatabaseCount('activity_log', 0);
    }

    public function test_a_short_name_is_made_from_the_name_or_cleaned(): void
    {
        $this->actingAs($this->admin());

        $this->post('/platform/companies', $this->newCompany(['name' => 'Ça Va Électronique']));
        $this->post('/platform/companies', $this->newCompany(['name' => 'Second', 'slug' => 'My Short Name']));

        $this->assertSame(['ca-va-electronique', 'my-short-name'], Tenant::orderBy('id')->pluck('slug')->all());
    }

    public function test_editing_a_company_logs_the_fields_before_and_after(): void
    {
        $company = $this->company('Acme Sensors');
        $this->actingAs($this->admin());

        $this->get(route('platform.companies.edit', $company))->assertOk()->assertSee('value="Acme Sensors"', false);
        $this->put(route('platform.companies.update', $company), ['name' => 'Acme Sensors Inc', 'slug' => $company->slug])
            ->assertRedirect(route('platform.companies.show', $company));

        $entry = ActivityEntry::where('action', 'company.updated')->sole();
        $this->assertSame(['name' => 'Acme Sensors'], $entry->before);
        $this->assertSame(['name' => 'Acme Sensors Inc'], $entry->after);

        $this->put(route('platform.companies.update', $company), ['name' => 'Acme Sensors Inc', 'slug' => $company->slug]);
        $this->assertSame(1, ActivityEntry::where('action', 'company.updated')->count(), 'saving without changes writes nothing');

        $this->get(route('platform.companies.show', $company))->assertSee('changed the company')->assertSee('Acme Sensors → Acme Sensors Inc');
    }

    public function test_the_list_shows_each_company_with_its_standing_and_the_totals(): void
    {
        $this->company('Active Co', ['ends_on' => today()->addMonths(6)]);
        $this->company('Ending Co', ['ends_on' => today()->addDays(9)]);
        $this->company('Expired Co', ['starts_on' => today()->subYear(), 'ends_on' => today()->subDay()]);
        $this->company('Suspended Co', ['status' => 'suspended']);
        $this->company('Later Co', ['starts_on' => today()->addWeek(), 'ends_on' => null]);
        $this->company('Bare Co', null);

        $response = $this->actingAs($this->admin())->get('/platform/companies')->assertOk();

        foreach (['Active Co', 'Ending Co', 'Expired Co', 'Suspended Co', 'Later Co', 'Bare Co',
            'Active', 'Ends in 10 days', 'Expired', 'Suspended', 'Starts later', 'No contract'] as $text) {
            $response->assertSee($text);
        }
        $response->assertSeeInOrder(['Companies', '6', 'With access', '2', 'Ending soon', '1', 'No access', '4']);
    }

    public function test_the_shell_offers_companies_to_the_super_admin_only(): void
    {
        $this->actingAs($this->admin())->get('/')->assertSee(route('platform.companies'), false)->assertSee('Platform');
        $this->actingAs($this->member())->get('/')->assertOk()->assertDontSee(route('platform.companies'), false);
    }
}
