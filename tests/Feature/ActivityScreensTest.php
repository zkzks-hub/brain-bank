<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActivityScreensTest extends TestCase
{
    use RefreshDatabase;

    private function entry(?Tenant $company, ?User $user, string $action = 'company.updated', array $fields = []): ActivityEntry
    {
        return ActivityEntry::create($fields + ['tenant_id' => $company?->id, 'user_id' => $user?->id, 'actor' => $user ? 'person' : 'system',
            'action' => $action, 'after' => ['name' => 'x'], 'ip_address' => '198.51.100.7']);
    }

    public function test_the_ceo_sees_everything_in_the_company_including_the_super_admin_and_nothing_else(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $admin = User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
        $member = $this->member($company, ['name' => 'Ada Lovelace'], department: 'Sales');
        $this->entry($company, $admin, 'workspace.opened');
        $this->entry($company, $member, 'contract.updated');
        $this->entry($other, $this->member($other, ['name' => 'Elsewhere Person']), 'company.updated');
        $this->entry(null, $member, 'access.signed_in');

        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('activity'))->assertOk()
            ->assertSee('Platform Owner')->assertSee('opened the workspace as Super Admin')
            ->assertSee('Ada Lovelace')->assertSee('198.51.100.7')
            ->assertDontSee('Elsewhere Person')->assertDontSee('signed in')
            ->assertSee('Export CSV')->assertDontSee('<script', false);

        $this->get(route('activity'));
        $opened = ActivityEntry::where('action', 'activity.opened')->get();
        $this->assertCount(1, $opened, 'opening the log is logged once per session');
        $this->assertSame(['scope' => 'all'], $opened->first()->after);
        $this->assertSame($ceo->id, $opened->first()->user_id);
    }

    public function test_m1_shows_the_department_and_everyone_else_sees_their_own(): void
    {
        $company = $this->company();
        $lead = $this->member($company, ['name' => 'Sales Lead'], department: 'Sales', permissions: ['M1']);
        $colleague = $this->member($company, ['name' => 'Sales Colleague'], department: 'Sales');
        $engineer = $this->member($company, ['name' => 'Site Person'], department: 'Site Engineer');
        $this->entry($company, $lead, 'contract.created');
        $this->entry($company, $colleague, 'contract.updated');
        $this->entry($company, $engineer, 'company.updated');

        $this->actingAs($lead)->get(route('activity'))->assertOk()
            ->assertSee('Sales Colleague')->assertSee('Sales Lead')->assertDontSee('Site Person')->assertDontSee('Export CSV');

        $this->actingAs($engineer)->get(route('activity'))->assertOk()->assertSee('My activity')
            ->assertSee('changed the company')->assertDontSee('Sales Colleague')->assertDontSee('198.51.100.7');
        $this->get(route('activity', ['person' => $colleague->id]))->assertDontSee('Sales Colleague');
        $this->assertSame(0, ActivityEntry::where('action', 'activity.opened')->where('user_id', $engineer->id)->count(), 'your own entries are not a sensitive read');

        $this->get(route('activity.export'))->assertNotFound();
    }

    public function test_filters_and_pages(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $member = $this->member($company, ['name' => 'Ada Lovelace']);
        foreach (range(1, 55) as $i) {
            $this->entry($company, $ceo, 'contract.updated');
        }
        $this->entry($company, $member, 'membership.updated', ['created_at' => now()->subDays(10)]);
        $last = $this->entry($company, $member, 'department.created');

        $this->actingAs($ceo);
        $page = $this->get(route('activity'))->assertOk()->assertSee('Older');
        $page->assertSee('before=', false);
        $this->get(route('activity', ['before' => $last->id - 50]))->assertOk()->assertSee('Newest');

        $this->get(route('activity', ['person' => $member->id]))->assertSee('added a department')->assertSee("changed a person&#039;s access", false)->assertDontSee('changed a contract');
        $this->get(route('activity', ['area' => 'people']))->assertSee('added a department')->assertDontSee('changed a contract');
        $this->get(route('activity', ['person' => $member->id, 'to' => now()->subDays(5)->format('Y-m-d')]))
            ->assertSee("changed a person&#039;s access", false)->assertDontSee('added a department');
        $this->get(route('activity', ['from' => 'not-a-date', 'area' => 'nope', 'person' => 'x']))->assertOk()->assertSee('changed a contract');
    }

    public function test_the_csv_export_needs_m4_and_is_logged(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => 'Chief Person']);
        $this->entry($company, $ceo, 'company.updated', ['after' => ['name' => '=HYPERLINK("x")']]);

        $response = $this->actingAs($ceo)->get(route('activity.export', ['area' => 'company']));
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $response->streamedContent();
        $this->assertStringStartsWith('id,time_utc,company,person,email,actor,action,object,object_id,before,after,ip_address,device,session', $csv);
        $this->assertStringContainsString('Chief Person', $csv);
        $this->assertStringContainsString('company.updated', $csv);

        $exported = ActivityEntry::where('action', 'activity.exported')->sole();
        $this->assertSame(['scope' => 'all', 'area' => 'company'], $exported->after);
        $this->assertSame($company->id, $exported->tenant_id);

        // A member given M4 exports what they can see: their own entries.
        $member = $this->member($company, ['name' => 'Ada Lovelace'], permissions: ['M4']);
        $this->entry($company, $member, 'contract.updated');
        $csv = $this->actingAs($member)->get(route('activity.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Ada Lovelace', $csv);
        $this->assertStringNotContainsString('Chief Person', $csv);
    }

    public function test_spreadsheet_formulas_are_neutralised(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company, ['name' => '=cmd|calc']);
        $this->entry($company, $ceo, 'company.updated');

        $csv = $this->actingAs($ceo)->get(route('activity.export'))->streamedContent();
        $this->assertStringContainsString("'=cmd|calc", $csv);
    }

    public function test_the_platform_log_is_the_super_admins(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $member = $this->member($company, ['name' => 'Ada Lovelace']);
        $this->entry(null, $member, 'access.signed_in');
        $this->entry($company, $ceo, 'contract.updated');

        $this->actingAs($ceo)->get(route('platform.activity'))->assertNotFound();
        $this->get(route('platform.activity.export'))->assertNotFound();

        $this->actingAs(User::factory()->superAdmin()->create());
        $this->get(route('platform.activity'))->assertOk()->assertSee('signed in')->assertSee('changed a contract')->assertSee('Acme Sensors');
        $this->get(route('platform.activity', ['company' => 'platform']))->assertSee('signed in')->assertDontSee('changed a contract');
        $this->get(route('platform.activity', ['company' => $company->id]))->assertDontSee('Ada Lovelace</strong> signed in', false)->assertSee('changed a contract');
        $this->get(route('platform.activity', ['person' => $member->id]))->assertSee('Ada Lovelace')->assertDontSee('changed a contract');

        $csv = $this->get(route('platform.activity.export', ['company' => 'platform']))->assertOk()->streamedContent();
        $this->assertStringContainsString('access.signed_in', $csv);
        $this->assertStringNotContainsString('contract.updated', $csv);
        $this->assertNull(ActivityEntry::where('action', 'activity.exported')->sole()->tenant_id);
    }

    public function test_my_profile_shows_my_place_switches_and_own_activity(): void
    {
        $company = $this->company();
        $member = $this->member($company, ['name' => 'Ada Lovelace'], department: 'Tech Support');
        $other = $this->member($company, ['name' => 'Someone Else']);
        $this->entry($company, $member, 'contract.updated');
        $this->entry(null, $member, 'access.signed_in');
        $this->entry($company, $other, 'department.created');

        $this->actingAs($member)->get(route('profile'))->assertOk()
            ->assertSee('Ada Lovelace')->assertSee('Tech Support')->assertSee('FAQ and compatibility')
            ->assertSee('changed a contract')->assertSee('signed in')->assertDontSee('added a department')->assertDontSee('<script', false);

        $this->actingAs(User::factory()->superAdmin()->create())->get(route('profile'))->assertOk()->assertSee('holds every permission');
    }
}
