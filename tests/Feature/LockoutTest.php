<?php

namespace Tests\Feature;

use App\Auth\SignIn;
use App\Mail\LockoutAlert;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class LockoutTest extends TestCase
{
    use RefreshDatabase;

    private function failSignIn(string $email, int $times = SignIn::MAX_FAILURES): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->post('/sign-in', ['email' => $email, 'password' => 'wrong password']);
        }
    }

    public function test_five_failures_lock_the_account_for_fifteen_minutes(): void
    {
        $user = $this->member(attributes: ['email' => 'ada@example.com']);
        $this->failSignIn('ada@example.com');

        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['email' => 'Too many failed attempts. Sign-in for this account is locked for 15 more minutes.']);
        $this->assertGuest();

        $this->travel(14)->minutes();
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->travel(2)->minutes();
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password'])->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
    }

    public function test_failures_and_the_lockout_are_logged_without_the_typed_text(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->failSignIn('ada@example.com');

        $failed = ActivityEntry::where('action', 'access.sign_in_failed')->get();
        $this->assertCount(5, $failed);
        $this->assertSame([$user->id], $failed->pluck('subject_id')->unique()->values()->all());
        $this->assertSame(['guest'], $failed->pluck('actor')->unique()->values()->all());
        $this->assertNull($failed->first()->user_id);
        $this->assertSame(1, ActivityEntry::where('action', 'access.locked_out')->where('subject_id', $user->id)->count());
        $this->assertStringNotContainsString('wrong password', ActivityEntry::all()->toJson());
    }

    public function test_an_unknown_email_is_locked_the_same_way_and_its_text_is_not_kept(): void
    {
        $this->failSignIn('nobody@example.com');

        $this->post('/sign-in', ['email' => 'nobody@example.com', 'password' => 'x'])
            ->assertSessionHasErrors(['email' => 'Too many failed attempts. Sign-in for this account is locked for 15 more minutes.']);
        $this->assertSame(5, ActivityEntry::where('action', 'access.sign_in_failed')->whereNull('subject_id')->count());
        $this->assertStringNotContainsString('nobody@example.com', ActivityEntry::all()->toJson());
    }

    public function test_the_lock_does_not_depend_on_the_network_address(): void
    {
        User::factory()->create(['email' => 'ada@example.com']);
        for ($i = 0; $i < SignIn::MAX_FAILURES; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'wrong']);
        }

        $this->assertGreaterThan(0, SignIn::lockedFor('ada@example.com'));
    }

    public function test_a_success_clears_the_count(): void
    {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->failSignIn('ada@example.com', 4);
        $this->post('/sign-in', ['email' => 'ada@example.com', 'password' => 'password']);
        $this->assertAuthenticatedAs($user);
        $this->post('/sign-out');

        $this->failSignIn('ada@example.com', 4);
        $this->assertSame(0, SignIn::lockedFor('ada@example.com'));
    }

    public function test_repeated_lockouts_email_the_super_admin(): void
    {
        Mail::fake();
        User::factory()->superAdmin()->create(['email' => 'owner@example.com']);
        User::factory()->create(['email' => 'ada@example.com']);

        foreach ([1, 2, 3] as $round) {
            $this->failSignIn('ada@example.com');
            $this->travel(16)->minutes();
        }

        Mail::assertQueued(LockoutAlert::class, 1);
        Mail::assertQueued(LockoutAlert::class, fn ($mail) => $mail->hasTo('owner@example.com') && $mail->lockouts === 3);
    }
}
