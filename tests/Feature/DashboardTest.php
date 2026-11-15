<?php

namespace Tests\Feature;

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_super_admin_sees_the_dashboard_prototype_in_the_shell(): void
    {
        $admin = User::factory()->superAdmin()->create(['name' => 'Ada Lovelace']);

        $this->actingAs($admin)->get('/')
            ->assertOk()
            ->assertSee('<aside class="rail">', false)
            ->assertSee('<nav class="tabbar" aria-label="Main">', false)
            ->assertSee('aria-current="page"', false)
            ->assertSee('Sample numbers.')
            ->assertSee('Coverage by family')
            ->assertSee('Cards waiting by topic')
            ->assertSee('Recent activity')
            ->assertDontSee(route('review'), false) // the Super Admin reviews inside a company
            ->assertSee('AL')
            ->assertDontSee('<script', false)
            ->assertDontSee('style="', false);
    }

    public function test_a_member_sees_an_empty_dashboard_with_their_company_and_no_sample_data(): void
    {
        $member = $this->member($this->company('Acme Sensors'));

        $this->actingAs($member)->get('/')
            ->assertOk()
            ->assertSee('Acme Sensors')
            ->assertSee('Nothing here yet')
            ->assertDontSee('Sample numbers.')
            ->assertDontSee('Coverage by family')
            ->assertDontSee(route('review'), false)
            ->assertDontSee('style="', false);
    }

    public function test_a_disabled_membership_does_not_open_the_workspace(): void
    {
        $member = User::factory()->create();
        $tenant = $this->company('Acme Sensors');
        Membership::create(['tenant_id' => $tenant->id, 'user_id' => $member->id, 'level' => 'member', 'status' => 'disabled']);

        $this->actingAs($member)->get('/')->assertForbidden()->assertSee('Your account has no workspace')->assertDontSee('Acme Sensors');
    }

    public function test_the_super_admin_inside_a_company_sees_its_empty_dashboard_not_the_sample(): void
    {
        $company = $this->company('Acme Sensors');

        $this->actingAs(User::factory()->superAdmin()->create())
            ->withSession([\App\Tenancy\Workspace::SESSION_KEY => $company->id])
            ->get('/')
            ->assertOk()
            ->assertSee('Acme Sensors')
            ->assertSee('Nothing waits for you') // the Super Admin may review the company's cards
            ->assertDontSee('Sample numbers.');
    }

    public function test_initials_take_the_first_letters_of_two_words(): void
    {
        $this->assertSame('MS', (new User(['name' => 'mohamed  saad elsayed']))->initials());
        $this->assertSame('A', (new User(['name' => 'Ada']))->initials());
        $this->assertSame('?', (new User(['name' => '  ']))->initials());
    }
}
