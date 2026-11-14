<?php

namespace Database\Factories;

use App\Auth\Totp;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'password' => static::$password ??= Hash::make('password'),
        ];
    }

    /** The Super Admin must use two-step verification, so the state includes a confirmed authenticator. */
    public function superAdmin(): static
    {
        return $this->state(fn () => ['is_super_admin' => true])->withTwoStep();
    }

    public function withTwoStep(?string $secret = null): static
    {
        return $this->state(fn () => ['two_factor_secret' => $secret ?? Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
    }

    public function disabled(): static
    {
        return $this->state(fn () => ['status' => 'disabled']);
    }
}
