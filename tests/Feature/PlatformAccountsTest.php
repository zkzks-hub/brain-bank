<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformAccountsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_super_admin_lists_and_finds_accounts_and_nobody_else_can(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => 'Chief Person']);
        $this->member($company, ['name' => 'Ada Lovelace', 'email' => 'ada@example.com'], department: 'Sales');

        $this->actingAs($ceo)->get(route('platform.accounts'))->assertNotFound();

        $this->actingAs(User::factory()->superAdmin()->create(['name' => 'Platform Owner']));
        $this->get(route('platform.accounts'))->assertOk()
            ->assertSee('Chief Person')->assertSee('Ada Lovelace')->assertSee('Acme Sensors · CEO')->assertSee('Super Admin')
            ->assertDontSee('<script', false);
        $this->get(route('platform.accounts', ['q' => 'ada@']))->assertSee('Ada Lovelace')->assertDontSee('Chief Person');
    }

    public function test_disabling_an_account_ends_its_sessions_everywhere_and_is_logged(): void
    {
        $member = $this->member($this->company(), department: 'Sales');
        SignIn::sessions()->insert(['id' => 'member-phone', 'user_id' => $member->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->post(route('platform.accounts.disable', $member))->assertRedirect(route('platform.accounts.show', $member));

        $this->assertFalse($member->fresh()->isActive());
        $this->assertSame(0, SignIn::sessions()->where('user_id', $member->id)->count());
        $entry = ActivityEntry::where('action', 'account.disabled')->sole();
        $this->assertNull($entry->tenant_id);
        $this->assertSame($admin->id, $entry->user_id);

        $this->post(route('platform.accounts.enable', $member))->assertRedirect();
        $this->assertTrue($member->fresh()->isActive());

        $this->post(route('platform.accounts.disable', $admin))->assertSessionHasErrors('account');
        $this->assertTrue($admin->fresh()->isActive());
    }

    public function test_the_super_admin_resets_someone_elses_two_step_verification(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('platform.accounts.show', $ceo))->assertOk()->assertSee('Reset two-step verification');
        $this->post(route('platform.accounts.reset-two-step', $ceo))->assertRedirect();

        $this->assertFalse($ceo->fresh()->hasTwoStep());
        $this->assertSame('access.two_step_reset', ActivityEntry::where('subject_id', $ceo->id)->latest('id')->value('action'));
        $this->post(route('platform.accounts.reset-two-step', $admin))->assertSessionHasErrors('account');
        $this->assertTrue($admin->fresh()->hasTwoStep());

        // The CEO must set it up again before anything else.
        $this->actingAs($ceo->fresh())->get(route('people'))->assertRedirect(route('account.two-step'));
    }

    public function test_manage_opens_the_company_and_lands_on_the_person(): void
    {
        $company = $this->company();
        $member = $this->member($company, ['name' => 'Ada Lovelace']);
        $membership = $this->membershipOf($member, $company);
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->get(route('platform.accounts.show', $member))->assertSee('value="/people/'.$membership->id.'"', false);
        $this->post(route('workspace.switch'), ['company' => $company->id, 'next' => '/people/'.$membership->id])->assertRedirect('/people/'.$membership->id);
        $this->get('/people/'.$membership->id)->assertOk()->assertSee('Ada Lovelace')->assertSee('Change level');

        foreach (['//evil.example', 'https://evil.example', '/people?x=1', '/\\evil.example'] as $next) {
            $this->post(route('workspace.switch'), ['company' => $company->id, 'next' => $next])->assertRedirect('/');
        }
    }
}
