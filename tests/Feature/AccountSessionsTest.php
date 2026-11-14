<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Http\Controllers\Account\SecurityController;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountSessionsTest extends TestCase
{
    use RefreshDatabase;

    private function openSession(User $user, string $id, string $agent = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile/15E148 Safari/604.1'): void
    {
        SignIn::sessions()->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '198.51.100.7',
            'user_agent' => $agent, 'payload' => '', 'last_activity' => time() - 600]);
    }

    public function test_the_security_page_lists_open_sessions(): void
    {
        $user = $this->member();
        $this->openSession($user, 'phone-session');
        $this->openSession($this->member(), 'someone-else');

        $this->actingAs($user)->get(route('account.security'))
            ->assertOk()
            ->assertSee('Where you are signed in')
            ->assertSee('Safari on iPhone')
            ->assertSee('198.51.100.7')
            ->assertSee('A session ends 14 days after sign-in.')
            ->assertDontSee('someone-else');
    }

    public function test_sign_out_everywhere_else_keeps_this_session(): void
    {
        $user = $this->member();
        $this->openSession($user, 'phone-session');
        $this->openSession($user, 'laptop-session');
        $other = $this->member();
        $this->openSession($other, 'not-mine');

        $this->actingAs($user)->post(route('account.sessions.end'))->assertRedirect(route('account.security'))
            ->assertSessionHas('status', 'Signed out of 2 other sessions.');

        $this->assertSame(0, SignIn::sessions()->where('user_id', $user->id)->count());
        $this->assertSame(1, SignIn::sessions()->where('user_id', $other->id)->count());
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['sessions' => 2], ActivityEntry::where('action', 'access.sessions_ended')->sole()->after);
    }

    public function test_changing_the_password_needs_the_current_one_and_ends_other_sessions(): void
    {
        $user = $this->member();
        $this->openSession($user, 'phone-session');
        $this->actingAs($user);

        $this->put(route('account.password'), ['current_password' => 'wrong', 'password' => 'a new long passphrase', 'password_confirmation' => 'a new long passphrase'])
            ->assertSessionHasErrors('current_password', null, 'password');
        $this->put(route('account.password'), ['current_password' => 'password', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertSessionHasErrors('password', null, 'password');

        $this->put(route('account.password'), ['current_password' => 'password', 'password' => 'a new long passphrase', 'password_confirmation' => 'a new long passphrase'])
            ->assertRedirect(route('account.security'));
        $this->assertTrue(Hash::check('a new long passphrase', $user->fresh()->password));
        $this->assertSame(0, SignIn::sessions()->where('id', 'phone-session')->count());
        $this->assertTrue(ActivityEntry::where('action', 'access.password_changed')->exists());
    }

    public function test_a_disabled_account_is_signed_out_at_its_next_request(): void
    {
        $user = $this->member();
        $this->actingAs($user)->get('/')->assertOk();

        User::whereKey($user->id)->update(['status' => 'disabled']);
        $this->actingAs($user->fresh())->get('/')->assertRedirect('/')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_sessions_end_after_14_days_for_members_and_12_hours_for_two_step_accounts(): void
    {
        $member = $this->member();
        $this->actingAs($member)->get('/')->assertOk();
        $this->travel(13)->days();
        $this->get('/')->assertOk();
        $this->travel(2)->days();
        $this->get('/')->assertRedirect('/');
        $this->assertGuest();
        $this->travelBack();

        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->get('/')->assertOk();
        $this->travel(11)->hours();
        $this->get('/')->assertOk();
        $this->travel(2)->hours();
        $this->get('/')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_device_names_are_readable(): void
    {
        $this->assertSame('Chrome on Windows', SecurityController::device('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36'));
        $this->assertSame('Edge on Windows', SecurityController::device('Mozilla/5.0 (Windows NT 10.0) AppleWebKit/537.36 Chrome/131.0 Safari/537.36 Edg/131.0'));
        $this->assertSame('Firefox on Mac', SecurityController::device('Mozilla/5.0 (Macintosh; Intel Mac OS X 14.5; rv:132.0) Gecko/20100101 Firefox/132.0'));
        $this->assertSame('Chrome on Android', SecurityController::device('Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36'));
        $this->assertSame('Browser', SecurityController::device(''));
    }
}
