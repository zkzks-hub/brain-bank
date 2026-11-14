<?php

namespace Tests\Feature;

use App\Access\Permissions;
use App\Models\ActivityEntry;
use App\Models\Department;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentsTest extends TestCase
{
    use RefreshDatabase;

    private function department(Tenant $company, string $name): Department
    {
        return $company->departments()->where('name', $name)->sole();
    }

    public function test_a_new_company_starts_with_the_plan_departments(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create())->post(route('platform.companies.store'), [
            'name' => 'Northwind', 'plan' => 'Standard', 'starts_on' => today()->format('Y-m-d'), 'ends_on' => today()->addYear()->format('Y-m-d'),
        ])->assertRedirect();

        $company = Tenant::where('name', 'Northwind')->sole();
        $this->assertSame(['Platform team', 'Sales', 'Site Engineer', 'Tech Support', 'Website Admin'], $company->departments()->orderBy('name')->pluck('name')->all());
        $this->assertSame(['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1'], $this->department($company, 'Sales')->permissions);
        $this->assertTrue($this->department($company, 'Platform team')->platform_team);
        $this->assertFalse($this->department($company, 'Sales')->platform_team);
    }

    public function test_a_ceo_adds_a_department_and_names_are_unique_per_company(): void
    {
        $company = $this->company();
        $this->actingAs($this->ceo($company));

        $this->get(route('departments'))->assertOk()->assertSee('Site Engineer')->assertSee('Platform team')->assertDontSee('<script', false);
        $this->post(route('departments.store'), ['name' => 'Field Service', 'permissions' => ['T3', 'R1', 'XX']])
            ->assertSessionHasErrors('permissions.2');
        $this->post(route('departments.store'), ['name' => 'Field Service', 'permissions' => ['T3', 'R1']])
            ->assertRedirect(route('departments'));

        $department = $this->department($company, 'Field Service');
        $this->assertSame(['R1', 'T3'], $department->permissions, 'kept in catalog order');
        $entry = ActivityEntry::where('action', 'department.created')->sole();
        $this->assertSame($company->id, $entry->tenant_id);
        $this->assertSame(['name' => 'Field Service', 'permissions' => ['R1', 'T3']], $entry->after);

        $this->post(route('departments.store'), ['name' => 'sales'])->assertSessionHasErrors('name');
        // Another company may use the same name.
        $this->company('Other Co')->departments()->create(['name' => 'Field Service']);
        $this->assertSame(2, Department::where('name', 'Field Service')->count());
    }

    public function test_changing_a_department_logs_the_changed_fields_and_leaves_its_people_as_they_are(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Sales');
        $sales = $this->department($company, 'Sales');
        $this->actingAs($this->ceo($company));

        $this->put(route('departments.update', $sales), ['name' => 'Sales', 'permissions' => ['R1', 'T4']])->assertRedirect(route('departments'));

        $entry = ActivityEntry::where('action', 'department.updated')->sole();
        $this->assertSame(['permissions' => ['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1']], $entry->before);
        $this->assertSame(['permissions' => ['R1', 'T4']], $entry->after);
        $this->assertSame(['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1'], $this->membershipOf($member, $company)->switches());

        $this->put(route('departments.update', $sales), ['name' => 'Sales', 'permissions' => ['T4', 'R1']])->assertSessionHas('status', 'Nothing changed.');
        $this->get(route('people.show', $this->membershipOf($member, $company)))->assertOk();
        $this->get(route('activity'))->assertSee('changed a department')->assertSee('removed R2, R3, T5, T6, M3, C1');
    }

    public function test_a_department_with_people_cannot_be_retired_and_a_retired_one_is_not_offered(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Tech Support');
        $support = $this->department($company, 'Tech Support');
        $website = $this->department($company, 'Website Admin');
        $this->actingAs($this->ceo($company));

        $this->post(route('departments.retire', $support))->assertSessionHasErrors('department');
        $this->assertNull($support->fresh()->retired_at);

        $this->post(route('departments.retire', $website))->assertRedirect(route('departments'));
        $this->assertNotNull($website->fresh()->retired_at);
        $this->put(route('people.department', $this->membershipOf($member, $company)), ['department_id' => $website->id])
            ->assertSessionHasErrors('department_id');

        $this->post(route('departments.restore', $website))->assertRedirect(route('departments'));
        $this->assertNull($website->fresh()->retired_at);
        $this->assertSame(['department.retired', 'department.restored'], ActivityEntry::where('subject_type', 'department')->orderBy('id')->pluck('action')->all());
    }

    public function test_the_platform_team_is_the_super_admins_and_members_cannot_open_departments(): void
    {
        $company = $this->company();
        $team = $this->department($company, 'Platform team');

        $this->actingAs($this->ceo($company));
        $this->get(route('departments.edit', $team))->assertForbidden();
        $this->put(route('departments.update', $team), ['name' => 'Ours now'])->assertForbidden();

        $this->actingAs($this->member($company, department: 'Sales'));
        $this->get(route('departments'))->assertNotFound();
        $this->post(route('departments.store'), ['name' => 'Mine'])->assertNotFound();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get(route('departments'))->assertNotFound(); // on the platform, not inside a company
        $this->withSession(['workspace.tenant_id' => $company->id])->put(route('departments.update', $team), [
            'name' => 'Platform team', 'permissions' => Permissions::DEFAULT_DEPARTMENTS[4]['permissions'] + [8 => 'M1'],
        ])->assertRedirect(route('departments'));
        $this->assertContains('M1', $team->fresh()->permissions);
    }
}
