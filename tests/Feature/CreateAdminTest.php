<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_super_admin(): void
    {
        $this->artisan('brainbank:create-admin')
            ->expectsQuestion('Email', 'Owner@Example.com')
            ->expectsQuestion('Name', 'Owner')
            ->expectsQuestion('Password (12 characters or more)', 'a long enough secret')
            ->expectsQuestion('Password again', 'a long enough secret')
            ->assertSuccessful();

        $user = User::where('email', 'owner@example.com')->firstOrFail();
        $this->assertTrue($user->is_super_admin);
        $this->assertTrue(Hash::check('a long enough secret', $user->password));
    }

    public function test_it_refuses_a_short_password(): void
    {
        $this->artisan('brainbank:create-admin')
            ->expectsQuestion('Email', 'owner@example.com')
            ->expectsQuestion('Name', 'Owner')
            ->expectsQuestion('Password (12 characters or more)', 'short')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_it_resets_an_existing_account_after_confirmation(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);

        $this->artisan('brainbank:create-admin')
            ->expectsQuestion('Email', 'owner@example.com')
            ->expectsConfirmation('An account with this email exists. Reset its password and make it Super Admin?', 'yes')
            ->expectsQuestion('Password (12 characters or more)', 'a brand new secret')
            ->expectsQuestion('Password again', 'a brand new secret')
            ->assertSuccessful();

        $this->assertTrue($user->fresh()->is_super_admin);
        $this->assertTrue(Hash::check('a brand new secret', $user->fresh()->password));
    }

    public function test_it_will_not_run_without_a_terminal(): void
    {
        $this->artisan('brainbank:create-admin', ['--no-interaction' => true])->assertFailed();
    }
}
