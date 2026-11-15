<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Mail\InvitationLink;
use App\Models\ActivityEntry;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PeopleTest extends TestCase
{
    use RefreshDatabase;

    private function departmentId(Tenant $company, string $name): int
    {
        return $company->departments()->where('name', $name)->value('id');
    }

    public function test_the_ceo_sees_the_people_of_their_company_only(): void
    {
        $company = $this->company();
        $this->member($company, ['name' => 'Ada Lovelace'], department: 'Sales');
        // A fixed email: the search also matches emails, and a random one can contain "ada".
        $this->member($company, ['name' => 'Alan Turing', 'email' => 'alan.turing@example.test']);
        $this->member($this->company('Other Co'), ['name' => 'Someone Else']);

        $this->actingAs($this->ceo($company, ['name' => 'Chief Person']))->get(route('people'))->assertOk()
            ->assertSee('Ada Lovelace')->assertSee('Alan Turing')->assertSee('Chief Person')->assertDontSee('Someone Else')
            ->assertSee('No department')->assertDontSee('<script', false);
        $this->get(route('people', ['department' => 'none']))->assertSee('Alan Turing')->assertDontSee('Ada Lovelace');
        $this->get(route('people', ['q' => 'ada']))->assertSee('Ada Lovelace')->assertDontSee('Alan Turing');
    }

    public function test_members_and_the_super_admin_on_the_platform_get_not_found(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Sales');
        $membership = $this->membershipOf($member, $company);

        $this->actingAs($member)->get(route('people'))->assertNotFound();
        $this->get(route('people.show', $membership))->assertNotFound();
        $this->put(route('people.permissions', $membership), ['permissions' => ['M2']])->assertNotFound();

        $this->actingAs(User::factory()->superAdmin()->create())->get(route('people'))->assertNotFound();
        $this->withSession(['workspace.tenant_id' => $company->id])->get(route('people'))->assertOk();
    }

    public function test_a_person_from_another_company_is_not_found(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $stranger = $this->membershipOf($this->member($other), $other);

        $this->actingAs($this->ceo($company))->get(route('people.show', $stranger))->assertNotFound();
        $this->post(route('people.disable', $stranger))->assertNotFound();
        $this->assertTrue($stranger->fresh()->isActive());
    }

    public function test_moving_a_person_gives_them_the_departments_starting_permissions_and_is_logged(): void
    {
        $company = $this->company();
        $person = $this->membershipOf($this->member($company, ['email' => 'ada@example.com']), $company);
        $this->actingAs($this->ceo($company));

        $this->put(route('people.department', $person), ['department_id' => $this->departmentId($company, 'Site Engineer')])
            ->assertRedirect(route('people.show', $person));

        $person->refresh();
        $this->assertSame('Site Engineer', $person->department->name);
        $this->assertSame(['R1', 'R2', 'R3', 'T1', 'T2', 'T3', 'C1'], $person->switches());
        $entry = ActivityEntry::where('action', 'membership.updated')->sole();
        $this->assertSame(['department' => null, 'permissions' => []], $entry->before);
        $this->assertSame(['account' => 'ada@example.com', 'department' => 'Site Engineer', 'permissions' => $person->switches()], $entry->after);

        $this->get(route('people.show', $person))->assertOk()
            ->assertSee("changed a person&#039;s access", false)->assertSee('empty → Site Engineer')->assertSee('added R1, R2, R3, T1, T2, T3, C1');
    }

    public function test_the_ceo_edits_a_members_switches(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Sales');
        $person = $this->membershipOf($member, $company);
        $this->actingAs($this->ceo($company));

        $this->put(route('people.permissions', $person), ['permissions' => ['R1', 'NOPE']])->assertSessionHasErrors('permissions.1');
        $this->put(route('people.permissions', $person), ['permissions' => ['M1', 'R1', 'T4']])->assertRedirect(route('people.show', $person));

        $this->assertSame(['R1', 'T4', 'M1'], $person->fresh()->switches());
        $this->assertTrue($member->fresh()->holds('M1', $company));
        $this->assertFalse($member->fresh()->holds('R2', $company));
        $entry = ActivityEntry::where('action', 'membership.updated')->sole();
        $this->assertSame(['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1'], $entry->before['permissions']);

        // Unticking everything is allowed.
        $this->put(route('people.permissions', $person), [])->assertRedirect();
        $this->assertSame([], $person->fresh()->switches());
    }

    public function test_a_ceo_cannot_change_themselves_another_ceo_or_the_platform_team(): void
    {
        $company = $this->company();
        $ceo = $this->ceo($company);
        $otherCeo = $this->membershipOf($this->ceo($company), $company);
        $teamMember = $this->membershipOf($this->member($company, ['two_factor_secret' => 'x', 'two_factor_confirmed_at' => now()], department: 'Platform team'), $company);
        $member = $this->membershipOf($this->member($company, department: 'Sales'), $company);
        $this->actingAs($ceo);

        foreach ([$this->membershipOf($ceo, $company), $otherCeo, $teamMember] as $person) {
            $this->get(route('people.show', $person))->assertOk()->assertDontSee('Save permissions');
            $this->put(route('people.permissions', $person), ['permissions' => ['M2']])->assertForbidden();
            $this->post(route('people.disable', $person))->assertForbidden();
        }
        $this->put(route('people.level', $member), ['level' => 'ceo'])->assertNotFound();
        $this->put(route('people.department', $member), ['department_id' => $this->departmentId($company, 'Platform team')])
            ->assertSessionHasErrors(['department_id' => 'Only the Super Admin places people in the platform team.']);
        $this->assertSame('Sales', $member->fresh()->department->name);
    }

    public function test_disabling_ends_access_to_the_company_and_its_sessions_when_it_was_the_last(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Sales');
        $person = $this->membershipOf($member, $company);
        SignIn::sessions()->insert(['id' => 'member-phone', 'user_id' => $member->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
        $this->actingAs($this->ceo($company));

        $this->post(route('people.disable', $person))->assertRedirect(route('people.show', $person));
        $this->assertSame('disabled', $person->fresh()->status);
        $this->assertSame(0, SignIn::sessions()->where('user_id', $member->id)->count());
        $this->assertSame(['account' => $member->email, 'sessions' => 1], ActivityEntry::where('action', 'membership.disabled')->sole()->after);

        $this->actingAs($member->fresh())->get('/')->assertForbidden()->assertSee('Your account has no workspace');

        $this->actingAs($this->ceo($company))->post(route('people.enable', $person))->assertRedirect();
        $this->assertTrue($person->fresh()->isActive());
        $this->actingAs($member->fresh())->get('/')->assertOk();
    }

    public function test_disabling_in_one_company_keeps_the_sessions_of_someone_in_another(): void
    {
        $company = $this->company();
        $member = $this->member($company);
        $other = $this->company('Other Co');
        Membership::create(['tenant_id' => $other->id, 'user_id' => $member->id, 'level' => 'member', 'permissions' => []]);
        SignIn::sessions()->insert(['id' => 'member-laptop', 'user_id' => $member->id, 'payload' => '', 'last_activity' => now()->getTimestamp()]);

        $this->actingAs($this->ceo($company))->post(route('people.disable', $this->membershipOf($member, $company)));

        $this->assertSame(1, SignIn::sessions()->where('user_id', $member->id)->count());
        $this->assertSame(['account' => $member->email], ActivityEntry::where('action', 'membership.disabled')->sole()->after);
    }

    public function test_the_super_admin_changes_a_level_and_places_people_in_the_platform_team(): void
    {
        $company = $this->company();
        $member = $this->member($company, department: 'Sales');
        $person = $this->membershipOf($member, $company);
        $this->actingAs(User::factory()->superAdmin()->create())->withSession(['workspace.tenant_id' => $company->id]);

        $this->put(route('people.department', $person), ['department_id' => $this->departmentId($company, 'Platform team')])->assertRedirect();
        $this->assertTrue($member->fresh()->requiresTwoStep(), 'the platform team needs two-step verification');
        $this->assertSame(12 * 3600, SignIn::maxSeconds($member->fresh()));

        $this->put(route('people.level', $person), ['level' => 'ceo'])->assertRedirect();
        $person->refresh();
        $this->assertTrue($person->isCeo());
        $this->assertNull($person->department_id);
        $this->assertSame(['R3', 'K5', 'M2', 'M3', 'M4', 'C1', 'C4'], $person->switches());

        $this->put(route('people.department', $person), ['department_id' => $this->departmentId($company, 'Sales')])
            ->assertSessionHasErrors(['department_id' => 'A CEO belongs to no department.']);
    }

    public function test_an_invitation_with_a_department_gives_its_starting_permissions(): void
    {
        Mail::fake();
        $company = $this->company();
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->get(route('platform.invitations.create', $company))->assertSee('Choose later')->assertSee('Tech Support');
        $this->post(route('platform.invitations.store', $company), [
            'name' => 'Grace Hopper', 'email' => 'grace@example.com', 'level' => 'member', 'department_id' => $this->departmentId($company, 'Tech Support'),
        ])->assertRedirect();
        $link = '';
        Mail::assertQueued(InvitationLink::class, function ($mail) use (&$link) {
            $link = $mail->link;

            return true;
        });
        $this->assertSame('Tech Support', Invitation::sole()->department->name);

        auth()->logout();
        $this->post($link, ['name' => 'Grace Hopper', 'password' => 'a long enough secret', 'password_confirmation' => 'a long enough secret'])->assertRedirect('/');

        $membership = User::where('email', 'grace@example.com')->sole()->memberships()->sole();
        $this->assertSame('Tech Support', $membership->department->name);
        $this->assertSame(['R1', 'R2', 'R3', 'T3', 'T5', 'T7', 'C1'], $membership->switches());
    }

    public function test_a_department_of_another_company_is_refused_on_an_invitation(): void
    {
        $company = $this->company();
        $other = $this->company('Other Co');
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->post(route('platform.invitations.store', $company), [
            'name' => 'Grace Hopper', 'email' => 'grace@example.com', 'level' => 'member', 'department_id' => $this->departmentId($other, 'Sales'),
        ])->assertSessionHasErrors('department_id');
        $this->assertSame(0, Invitation::count());
    }
}
