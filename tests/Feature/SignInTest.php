<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignInTest extends TestCase
{
    use RefreshDatabase;

    private const FAILED = 'Sign-in failed. Check the email and password and try again.';

    public function test_a_user_signs_in_and_sees_the_home_screen(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com', 'password' => 'correct horse battery']);

        $this->post('/sign-in', ['email' => ' ADA@example.com ', 'password' => 'correct horse battery'])
            ->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_sign_in_at);
        $this->get('/')->assertOk()->assertSee(e($user->name), false)->assertSee('Dashboard')->assertSee('Sign out');
    }

    public function test_wrong_password_and_unknown_email_get_the_same_message(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        foreach ([['ada@example.com', 'wrong password'], ['nobody@example.com', 'whatever'], ['not-an-email', 'x'], ['', '']] as [$email, $password]) {
            $this->from('/')->post('/sign-in', ['email' => $email, 'password' => $password])
                ->assertRedirect('/')
                ->assertSessionHasErrors(['email' => self::FAILED]);
        }

        $this->assertGuest();
    }

    public function test_a_disabled_account_cannot_sign_in(): void
    {
        User::factory()->disabled()->create(['email' => 'off@example.com']);

        $this->post('/sign-in', ['email' => 'off@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => self::FAILED]);

        $this->assertGuest();
    }

    public function test_attempts_are_limited_per_account(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'wrong']);
        }

        // Even the right password is refused while the limit holds.
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many attempts.', session('errors')->first('email'));
        $this->assertGuest();
    }

    public function test_sign_out_ends_the_session(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/sign-out')->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_signed_in_users_get_not_found_for_unknown_addresses(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/nothing-here')->assertNotFound()->assertSee('Not Found');
        $this->getJson('/api/nothing-here')->assertNotFound();
        $this->getJson('/api/me')->assertOk()->assertJsonStructure(['id', 'name']);
    }
}
