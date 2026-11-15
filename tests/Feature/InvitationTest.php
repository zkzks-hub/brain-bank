<?php

namespace Tests\Feature;

use App\Mail\AddedToCompany;
use App\Mail\InvitationLink;
use App\Models\ActivityEntry;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use RefreshDatabase;

    private function invite(array $fields = []): array
    {
        $company = $this->company('Acme Sensors');
        $this->actingAs(User::factory()->superAdmin()->create());

        $response = $this->post(route('platform.invitations.store', $company), $fields + [
            'name' => 'Grace Hopper', 'email' => ' Grace@Example.com ', 'level' => 'member',
        ]);

        return [$company, $response];
    }

    private function linkFrom($response): string
    {
        return $response->baseResponse->getSession()->get('invitation_link')['link'];
    }

    public function test_the_super_admin_invites_a_person_and_sees_the_link_once(): void
    {
        Mail::fake();
        [$company, $response] = $this->invite();

        $response->assertRedirect(route('platform.companies.show', $company))->assertSessionHas('invitation_link');
        $link = $this->linkFrom($response);
        $invitation = Invitation::sole();

        $this->assertSame('grace@example.com', $invitation->email);
        $this->assertSame('member', $invitation->level);
        $this->assertNotSame(substr($link, -48), $invitation->token_hash, 'only the hash is stored');
        $this->assertSame(hash('sha256', substr($link, -48)), $invitation->token_hash);
        $this->assertEqualsWithDelta(72 * 3600, now()->diffInSeconds($invitation->expires_at), 5);
        Mail::assertQueued(InvitationLink::class, fn ($mail) => $mail->hasTo('grace@example.com') && $mail->link === $link);
        $this->assertSame(1, ActivityEntry::where('action', 'invitation.sent')->where('tenant_id', $company->id)->count());

        $this->get(route('platform.companies.show', $company))->assertSee('Invitations waiting')->assertSee('grace@example.com');
    }

    public function test_the_person_sets_a_password_and_is_signed_in(): void
    {
        Mail::fake();
        [$company, $response] = $this->invite(['level' => 'member']);
        $link = $this->linkFrom($response);
        auth()->logout();

        $this->get($link)->assertOk()->assertSee('Join Acme Sensors')->assertSee('grace@example.com');
        $this->post($link, ['name' => 'Grace B. Hopper', 'password' => 'a long enough secret', 'password_confirmation' => 'a long enough secret'])
            ->assertRedirect('/');

        $user = User::where('email', 'grace@example.com')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('Grace B. Hopper', $user->name);
        $this->assertSame('member', $user->memberships()->sole()->level);
        $this->assertNotNull(Invitation::sole()->accepted_at);
        $this->assertSame(['invitation.accepted'], ActivityEntry::where('tenant_id', $company->id)->where('user_id', $user->id)->pluck('action')->all());
        $this->assertTrue(ActivityEntry::where('action', 'access.password_set')->where('user_id', $user->id)->exists());

        // Single use.
        auth()->logout();
        $this->get($link)->assertStatus(410)->assertSee('This link no longer works');
    }

    public function test_a_ceo_is_sent_to_set_up_two_step_verification_after_joining(): void
    {
        Mail::fake();
        [, $response] = $this->invite(['level' => 'ceo']);
        $link = $this->linkFrom($response);
        auth()->logout();

        $this->post($link, ['name' => 'Grace Hopper', 'password' => 'a long enough secret', 'password_confirmation' => 'a long enough secret']);
        $this->get('/')->assertRedirect(route('account.two-step'));
    }

    public function test_password_rules_apply(): void
    {
        Mail::fake();
        [, $response] = $this->invite();
        $link = $this->linkFrom($response);
        auth()->logout();

        $this->post($link, ['name' => 'Grace', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($link, ['name' => 'Grace', 'password' => 'a long enough secret', 'password_confirmation' => 'something else'])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->assertNull(Invitation::sole()->accepted_at);
    }

    public function test_expired_cancelled_and_unknown_links_get_the_same_page(): void
    {
        Mail::fake();
        [$company, $response] = $this->invite();
        $link = $this->linkFrom($response);
        auth()->logout();

        $this->travel(73)->hours();
        $this->get($link)->assertStatus(410);
        $this->post($link, ['name' => 'G', 'password' => 'a long enough secret', 'password_confirmation' => 'a long enough secret'])->assertStatus(410);
        $this->travelBack();

        Invitation::sole()->forceFill(['cancelled_at' => now()])->save();
        $this->get($link)->assertStatus(410);
        $this->get(route('invitation.show', str_repeat('x', 48)))->assertStatus(410)->assertSee('This link no longer works');
        $this->assertSame(0, User::where('email', 'grace@example.com')->count());
    }

    public function test_sending_again_replaces_the_link_and_cancel_closes_it(): void
    {
        Mail::fake();
        [$company, $response] = $this->invite();
        $first = $this->linkFrom($response);
        $invitation = Invitation::sole();

        $second = $this->linkFrom($this->post(route('platform.invitations.resend', [$company, $invitation])));
        $this->assertNotSame($first, $second);
        Mail::assertQueued(InvitationLink::class, 2);

        $this->delete(route('platform.invitations.destroy', [$company, $invitation]))->assertRedirect();
        $this->assertNotNull($invitation->fresh()->cancelled_at);
        auth()->logout();

        $this->get($first)->assertStatus(410);
        $this->get($second)->assertStatus(410);
        $this->assertSame(['invitation.sent', 'invitation.resent', 'invitation.cancelled'],
            ActivityEntry::where('tenant_id', $company->id)->orderBy('id')->pluck('action')->all());
    }

    public function test_an_existing_account_is_given_access_at_once(): void
    {
        Mail::fake();
        $other = $this->company('Other Co');
        $person = $this->member($other, ['email' => 'grace@example.com', 'name' => 'Grace Hopper']);

        [$company, $response] = $this->invite();
        $response->assertSessionMissing('invitation_link')->assertSessionHas('status');

        $this->assertSame(0, Invitation::count());
        $this->assertTrue(Membership::where('tenant_id', $company->id)->where('user_id', $person->id)->where('level', 'member')->exists());
        Mail::assertQueued(AddedToCompany::class, fn ($mail) => $mail->hasTo('grace@example.com'));
        $this->assertTrue(ActivityEntry::where('tenant_id', $company->id)->where('action', 'membership.created')->exists());
    }

    public function test_refused_cases(): void
    {
        Mail::fake();
        $company = $this->company('Acme Sensors');
        $admin = User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
        $this->member($company, ['email' => 'in@example.com']);
        User::factory()->disabled()->create(['email' => 'off@example.com']);
        $this->actingAs($admin);

        foreach (['owner@example.com', 'in@example.com', 'off@example.com', 'not an email'] as $email) {
            $this->post(route('platform.invitations.store', $company), ['name' => 'X', 'email' => $email, 'level' => 'member'])
                ->assertSessionHasErrors('email');
        }
        $this->post(route('platform.invitations.store', $company), ['name' => 'X', 'email' => 'new@example.com', 'level' => 'admin'])
            ->assertSessionHasErrors('level');

        $this->post(route('platform.invitations.store', $company), ['name' => 'X', 'email' => 'new@example.com', 'level' => 'member'])->assertSessionHasNoErrors();
        $this->post(route('platform.invitations.store', $company), ['name' => 'X', 'email' => 'new@example.com', 'level' => 'member'])
            ->assertSessionHasErrors('email');

        $this->assertSame(1, Invitation::count());
    }

    public function test_only_the_super_admin_can_invite(): void
    {
        $company = $this->company();
        $this->actingAs($this->member($company));

        $this->get(route('platform.invitations.create', $company))->assertNotFound();
        $this->post(route('platform.invitations.store', $company), ['name' => 'X', 'email' => 'x@example.com', 'level' => 'member'])->assertNotFound();
        $this->assertSame(0, Invitation::count());
    }

    public function test_the_link_is_shown_with_a_warning_when_mail_only_goes_to_the_log(): void
    {
        config(['mail.default' => 'log']);
        [$company, $response] = $this->invite();

        $this->assertFalse($response->baseResponse->getSession()->get('invitation_link')['mailed']);
        $this->get(route('platform.companies.show', $company))->assertSee('The email was not sent')->assertSee('/invitation/', false);
    }
}
