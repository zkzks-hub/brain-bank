<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Http\Controllers\PasswordResetController;
use App\Mail\PasswordResetLink;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private function linkFor(string $email): string
    {
        $this->post(route('password.email'), ['email' => $email])->assertSessionHas('status', PasswordResetController::SENT);
        $link = null;
        Mail::assertQueued(PasswordResetLink::class, function ($mail) use (&$link) {
            $link = $mail->link;

            return true;
        });

        return $link;
    }

    public function test_the_same_answer_for_known_unknown_and_disabled_emails(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'ada@example.com']);
        User::factory()->disabled()->create(['email' => 'off@example.com']);

        foreach (['ADA@example.com', 'nobody@example.com', 'off@example.com'] as $email) {
            $this->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHas('status', PasswordResetController::SENT);
        }

        Mail::assertQueued(PasswordResetLink::class, 1);
        Mail::assertQueued(PasswordResetLink::class, fn ($mail) => $mail->hasTo('ada@example.com'));
        $this->assertSame(1, ActivityEntry::where('action', 'access.password_link_sent')->count());
        $this->get(route('password.request'))->assertOk();
    }

    public function test_the_link_sets_a_new_password_once_and_ends_every_session(): void
    {
        Mail::fake();
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        SignIn::sessions()->insert(['id' => 'old-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        $link = $this->linkFor('ada@example.com');

        $this->get($link)->assertOk()->assertSee('Choose a new password');
        $token = basename(parse_url($link, PHP_URL_PATH));
        $fields = ['token' => $token, 'email' => 'ada@example.com', 'password' => 'brand new passphrase', 'password_confirmation' => 'brand new passphrase'];

        $this->post(route('password.update'), $fields)->assertRedirect('/')->assertSessionHas('status');
        $this->assertTrue(Hash::check('brand new passphrase', $user->fresh()->password));
        $this->assertSame(0, SignIn::sessions()->where('user_id', $user->id)->count());
        $this->assertTrue(ActivityEntry::where('action', 'access.password_reset')->where('user_id', $user->id)->exists());
        $this->assertGuest();

        // Used once.
        $this->post(route('password.update'), ['password' => 'another passphrase!', 'password_confirmation' => 'another passphrase!'] + $fields)
            ->assertSessionHasErrors('password');

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'brand new passphrase'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_or_expired_token_is_refused(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $link = $this->linkFor('ada@example.com');
        $token = basename(parse_url($link, PHP_URL_PATH));
        $fields = ['email' => 'ada@example.com', 'password' => 'brand new passphrase', 'password_confirmation' => 'brand new passphrase'];

        $this->post(route('password.update'), ['token' => 'wrong'] + $fields)->assertSessionHasErrors('password');
        $this->travel(61)->minutes();
        $this->post(route('password.update'), ['token' => $token] + $fields)->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_reset_opens_a_locked_account(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 0; $i < SignIn::MAX_FAILURES; $i++) {
            $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'wrong']);
        }
        $this->assertGreaterThan(0, SignIn::lockedFor('ada@example.com'));

        $token = basename(parse_url($this->linkFor('ada@example.com'), PHP_URL_PATH));
        $this->post(route('password.update'), ['token' => $token, 'email' => 'ada@example.com',
            'password' => 'brand new passphrase', 'password_confirmation' => 'brand new passphrase']);

        $this->assertSame(0, SignIn::lockedFor('ada@example.com'));
    }

    public function test_disabling_an_account_ends_its_sessions_and_links(): void
    {
        Mail::fake();
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $this->linkFor('ada@example.com');
        SignIn::sessions()->insert(['id' => 'open-session', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $user->forceFill(['status' => 'disabled'])->save();

        $this->assertSame(0, SignIn::sessions()->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('password_reset_tokens')->where('email', 'ada@example.com')->count());
    }

    public function test_the_password_link_command_prints_a_working_link(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->artisan('brainbank:password-link', ['email' => 'ada@example.com'])
            ->expectsOutputToContain('/reset-password/')
            ->assertSuccessful();
        $this->artisan('brainbank:password-link', ['email' => 'nobody@example.com'])->assertFailed();
        $this->assertSame(1, DB::table('password_reset_tokens')->count());
    }
}
