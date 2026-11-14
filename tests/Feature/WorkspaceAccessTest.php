<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Membership;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_work_only_while_a_contract_covers_today(): void
    {
        $cases = [
            'running' => [['ends_on' => today()->addMonth()], true],
            'last day' => [['ends_on' => today()], true],
            'no end date' => [['ends_on' => null], true],
            'expired' => [['starts_on' => today()->subYear(), 'ends_on' => today()->subDay()], false],
            'suspended' => [['status' => 'suspended'], false],
            'ended' => [['status' => 'ended'], false],
            'starts tomorrow' => [['starts_on' => today()->addDay()], false],
            'no contract' => [null, false],
        ];

        foreach ($cases as $name => [$contract, $open]) {
            $member = $this->member($this->company("Co {$name}", $contract));
            $response = $this->actingAs($member)->get('/');

            if ($open) {
                $response->assertOk()->assertSee("Co {$name}");
            } else {
                $response->assertForbidden()->assertSee("Access to Co {$name} is paused")->assertSee('Sign out')->assertDontSee('<script', false);
            }
        }
    }

    public function test_a_paused_member_is_stopped_on_every_screen_and_the_api_but_can_sign_out(): void
    {
        $member = $this->member($this->company('Acme Sensors', ['status' => 'suspended']));
        $this->actingAs($member);

        $this->get('/review')->assertForbidden();
        $this->get('/somewhere-else')->assertForbidden();
        $this->getJson('/api/me')->assertForbidden()->assertJson(['message' => 'Access to this workspace is paused.']);

        $this->post('/sign-out')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_a_member_of_two_companies_lands_where_access_runs_and_can_switch(): void
    {
        $paused = $this->company('Alpha Paused', ['status' => 'suspended']);
        $running = $this->company('Beta Running');
        $third = $this->company('Gamma Running');
        $member = $this->member($paused);
        Membership::create(['tenant_id' => $running->id, 'user_id' => $member->id, 'level' => 'member']);
        Membership::create(['tenant_id' => $third->id, 'user_id' => $member->id, 'level' => 'member']);

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('Beta Running')
            ->assertSee('Switch to')
            ->assertSee('value="'.$third->id.'"', false)
            ->assertSee('value="'.$paused->id.'"', false);

        $this->post('/workspace', ['company' => $third->id])->assertRedirect('/');
        $this->assertSame($third->id, session(Workspace::SESSION_KEY));
        $this->get('/')->assertOk()->assertSee('Gamma Running');

        // Switching to the paused company shows the paused page, with a way back.
        $this->post('/workspace', ['company' => $paused->id]);
        $this->get('/')->assertForbidden()->assertSee('Access to Alpha Paused is paused')->assertSee('Your other companies')->assertSee('Beta Running');
        $this->post('/workspace', ['company' => $running->id])->assertRedirect('/');
        $this->get('/')->assertOk();
    }

    public function test_a_member_cannot_switch_into_a_company_they_do_not_belong_to(): void
    {
        $member = $this->member($this->company('Mine'));
        $stranger = $this->company('Not Mine');
        $disabled = $this->company('Left');
        Membership::create(['tenant_id' => $disabled->id, 'user_id' => $member->id, 'level' => 'member', 'status' => 'disabled']);
        $this->actingAs($member);

        $this->post('/workspace', ['company' => $stranger->id])->assertNotFound();
        $this->post('/workspace', ['company' => $disabled->id])->assertNotFound();
        $this->post('/workspace', ['company' => 'platform'])->assertNotFound();

        // A company id left in the session from before is ignored.
        $this->withSession([Workspace::SESSION_KEY => $stranger->id])->get('/')->assertOk()->assertSee('Mine')->assertDontSee('Not Mine');
        $this->get('/')->assertDontSee('Switch to');
    }

    public function test_the_super_admin_opens_a_company_and_it_is_logged_once(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $company = $this->company('Acme Sensors', ['status' => 'suspended']);
        $this->actingAs($admin);

        $this->post('/workspace', ['company' => $company->id])->assertRedirect('/');
        $this->post('/workspace', ['company' => $company->id]);
        $this->assertSame(1, ActivityEntry::where(['tenant_id' => $company->id, 'action' => 'workspace.opened', 'user_id' => $admin->id])->count());

        // Never blocked, but told the company has no running contract.
        $this->get('/')
            ->assertOk()
            ->assertSee('Acme Sensors has no running contract.')
            ->assertSee('Back to the platform')
            ->assertSee(route('platform.companies.show', $company), false);

        $this->post('/workspace', ['company' => 'platform'])->assertRedirect(route('platform.companies'));
        $this->assertNull(session(Workspace::SESSION_KEY));
        $this->get('/')->assertOk()->assertSee('Sample numbers.');
        $this->post('/workspace', ['company' => 999999])->assertNotFound();
    }

    public function test_guests_cannot_switch(): void
    {
        $this->post('/workspace', ['company' => 1])->assertRedirect('/');
    }
}
