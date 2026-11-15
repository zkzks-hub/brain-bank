<?php

namespace Tests\Feature;

use App\Auth\RecoveryCodes;
use App\Auth\SignIn;
use App\Auth\Totp;
use App\Mail\LockoutAlert;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TwoStepTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function now(): string
    {
        return Totp::code(self::SECRET, intdiv(now()->getTimestamp(), 30));
    }

    public function test_codes_match_the_rfc_6238_test_values(): void
    {
        $secret = Totp::base32Encode('12345678901234567890');

        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame('005924', Totp::code($secret, intdiv(1234567890, 30)));
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
        $this->assertSame(intdiv(59, 30), Totp::verify($secret, '287 082', null, 59));
        $this->assertNull(Totp::verify($secret, '287082', intdiv(59, 30), 59), 'a used step is refused');
        $this->assertNull(Totp::verify($secret, '287082', null, 59 + 120), 'too old');
        $this->assertSame(32, strlen(Totp::newSecret()));
    }

    public function test_an_account_with_two_step_needs_the_code_after_the_password(): void
    {
        $user = User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])->assertRedirect(route('two-step.challenge'));
        $this->assertGuest();
        $this->get(route('two-step.challenge'))->assertOk()->assertSee('Enter your code');

        $this->post(route('two-step.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertSame(1, ActivityEntry::where('action', 'access.two_step_failed')->where('subject_id', $user->id)->count());

        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['method' => 'two-step'], ActivityEntry::where('action', 'access.signed_in')->sole()->after);
    }

    public function test_a_code_works_once(): void
    {
        User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $code = $this->now();

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->post(route('two-step.verify'), ['code' => $code])->assertRedirect('/');
        $this->post('/sign-out');

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->post(route('two-step.verify'), ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_the_code_step_expires_and_needs_the_password_first(): void
    {
        User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);

        $this->get(route('two-step.challenge'))->assertRedirect('/');
        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/');
        $this->assertGuest();

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->travel(SignIn::PENDING_SECONDS + 5)->seconds();
        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/')->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_five_wrong_codes_lock_the_code_step_everywhere_and_tell_the_super_admin(): void
    {
        Mail::fake();
        User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
        $user = User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $locked = 'Too many wrong codes. Sign-in for this account is locked for 15 more minutes. '
            .'If you did not type them, someone knows your password: set a new one with Forgot your password?';

        // Someone with the password tries codes from many networks: they count together.
        for ($i = 0; $i < SignIn::MAX_CODE_FAILURES; $i++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => "198.51.100.{$i}"])->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])
                ->assertRedirect(route('two-step.challenge'));
            $response = $this->post(route('two-step.verify'), ['code' => '000000']);
        }

        $response->assertRedirect('/')->assertSessionHasErrors(['email' => $locked]);
        $this->assertSame(['account' => 'ada@example.com', 'lock' => 'the code step'], ActivityEntry::where('action', 'access.locked_out')->sole()->after);
        Mail::assertQueued(LockoutAlert::class, fn ($mail) => $mail->hasTo('owner@example.com') && $mail->reason === 'codes');

        // Even the right password and the right code wait, from any network.
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => $locked]);
        $this->assertGuest();

        $this->travel(SignIn::LOCK_MINUTES + 1)->minutes();
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])->assertRedirect(route('two-step.challenge'));
        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_code_step_already_open_is_stopped_by_the_lock(): void
    {
        User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        foreach (range(1, SignIn::MAX_CODE_FAILURES) as $i) {
            SignIn::codeFailed(User::where('email', 'ada@example.com')->sole());
        }

        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/')->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->get(route('two-step.challenge'))->assertRedirect('/');
    }

    public function test_wrong_codes_do_not_count_against_the_password(): void
    {
        User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        for ($i = 0; $i < SignIn::MAX_CODE_FAILURES - 1; $i++) {
            $this->post(route('two-step.verify'), ['code' => '000000']);
        }
        $this->post(route('two-step.verify'), ['code' => $this->now()])->assertRedirect('/');
        $this->assertAuthenticated();
        $this->post('/sign-out');

        // The right code started the count again.
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        for ($i = 0; $i < SignIn::MAX_CODE_FAILURES - 1; $i++) {
            $this->post(route('two-step.verify'), ['code' => '000000'])->assertSessionHasErrors('code');
        }
    }

    public function test_a_code_is_checked_against_the_saved_account_so_two_requests_cannot_share_it(): void
    {
        $user = User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $codes = RecoveryCodes::replace($user);

        // Two requests load the account at the same moment; the first one uses the code.
        $first = User::find($user->id);
        $second = User::find($user->id);
        $this->assertSame('two-step', SignIn::useCode($first, $this->now()));
        $this->assertNull(SignIn::useCode($second, $this->now()), 'the second request sees the used step');

        $first = User::find($user->id);
        $second = User::find($user->id);
        $this->assertSame('recovery code', SignIn::useCode($first, $codes[0]));
        $this->assertNull(SignIn::useCode($second, $codes[0]), 'the second request sees the used recovery code');
        $this->assertSame(RecoveryCodes::COUNT - 1, RecoveryCodes::left($user->fresh()));
    }

    public function test_using_a_code_locks_the_account_row(): void
    {
        $user = User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $queries = [];
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        SignIn::useCode($user, '000000');

        $this->assertNotEmpty(array_filter($queries, fn ($sql) => str_contains($sql, 'from `users`') && str_contains($sql, 'for update')));
    }

    public function test_a_recovery_code_signs_in_once(): void
    {
        $user = User::factory()->withTwoStep(self::SECRET)->create(['email' => 'ada@example.com']);
        $codes = RecoveryCodes::replace($user);

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->post(route('two-step.verify'), ['code' => strtoupper($codes[0])])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(RecoveryCodes::COUNT - 1, RecoveryCodes::left($user->fresh()));
        $this->post('/sign-out');

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->post(route('two-step.verify'), ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertGuest();
        $this->assertStringNotContainsString($codes[1], (string) $user->fresh()->getRawOriginal('two_factor_recovery_codes'));
    }

    public function test_the_super_admin_and_ceos_must_set_it_up_first(): void
    {
        $admin = User::factory()->create(['is_super_admin' => true]);
        $ceo = $this->member(level: 'ceo');
        $member = $this->member();

        foreach ([$admin, $ceo] as $user) {
            $this->actingAs($user)->get('/')->assertRedirect(route('account.two-step'));
            $this->actingAs($user)->get(route('account.security'))->assertRedirect(route('account.two-step'));
            $this->actingAs($user)->getJson('/api/me')->assertForbidden();
            $this->actingAs($user)->get(route('account.two-step'))->assertOk()->assertSee('Your account needs this before you continue.')->assertSee('<svg', false);
        }

        $this->actingAs($member)->get('/')->assertOk();
    }

    public function test_setting_it_up_with_a_code_from_the_app(): void
    {
        $user = User::factory()->create(['is_super_admin' => true]);
        $this->actingAs($user)->get(route('account.two-step'))->assertOk();
        $secret = str_replace(' ', '', $this->get(route('account.two-step'))->viewData('key'));

        $this->post(route('account.two-step.store'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertFalse($user->fresh()->hasTwoStep());

        $this->post(route('account.two-step.store'), ['code' => Totp::code($secret, intdiv(now()->getTimestamp(), 30))])
            ->assertRedirect(route('account.recovery-codes'));
        $this->assertTrue($user->fresh()->hasTwoStep());
        $this->assertSame($secret, $user->fresh()->two_factor_secret);
        $this->assertStringNotContainsString($secret, (string) $user->fresh()->getRawOriginal('two_factor_secret'), 'stored encrypted');

        $this->get(route('account.recovery-codes'))->assertOk()->assertSee('Keep your recovery codes');
        $this->get(route('account.recovery-codes'))->assertRedirect(route('account.security'));
        $this->get('/')->assertOk();
        $this->assertTrue(ActivityEntry::where('action', 'access.two_step_enabled')->where('user_id', $user->id)->exists());
    }

    public function test_only_accounts_that_do_not_need_it_can_turn_it_off(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $this->actingAs($admin)->delete(route('account.two-step.destroy'), ['password' => 'password'])->assertNotFound();
        $this->assertTrue($admin->fresh()->hasTwoStep());

        $member = User::factory()->withTwoStep()->create();
        $this->member(attributes: [])->memberships()->first()->update(['user_id' => $member->id]);
        $this->actingAs($member)->delete(route('account.two-step.destroy'), ['password' => 'wrong'])->assertSessionHasErrors('password', null, 'off');
        $this->actingAs($member)->delete(route('account.two-step.destroy'), ['password' => 'password'])->assertRedirect(route('account.security'));
        $this->assertFalse($member->fresh()->hasTwoStep());
    }

    public function test_new_recovery_codes_need_the_password(): void
    {
        $admin = User::factory()->superAdmin()->create();
        $old = RecoveryCodes::replace($admin);

        $this->actingAs($admin)->post(route('account.recovery-codes.replace'), ['password' => 'wrong'])->assertSessionHasErrors('password', null, 'codes');
        $this->post(route('account.recovery-codes.replace'), ['password' => 'password'])->assertRedirect(route('account.recovery-codes'));
        $this->assertFalse(RecoveryCodes::use($admin->fresh(), $old[0]));
    }

    public function test_the_reset_command_turns_it_off_and_ends_sessions(): void
    {
        $admin = User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
        SignIn::sessions()->insert(['id' => 'admin-session', 'user_id' => $admin->id, 'payload' => '', 'last_activity' => time()]);

        $this->artisan('brainbank:reset-two-step', ['email' => 'owner@example.com'])->assertSuccessful();

        $this->assertFalse($admin->fresh()->hasTwoStep());
        $this->assertSame(0, SignIn::sessions()->where('user_id', $admin->id)->count());
        $this->assertTrue(ActivityEntry::where('action', 'access.two_step_reset')->where('actor', 'system')->exists());
    }
}
