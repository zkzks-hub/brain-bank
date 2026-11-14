<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Creates the Super Admin, or resets an existing account's password and makes
 * it Super Admin. Interactive only, so the password never sits in a command
 * line, a cron entry or shell history.
 */
class CreateAdmin extends Command
{
    protected $signature = 'brainbank:create-admin';

    protected $description = 'Create the Super Admin account (asks for name, email and password)';

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Run this in an interactive terminal (SSH).');

            return self::FAILURE;
        }

        $email = Str::lower(trim((string) $this->ask('Email')));
        $user = User::where('email', $email)->first();

        if ($user && ! $this->confirm("An account with this email exists. Reset its password and make it Super Admin?")) {
            return self::FAILURE;
        }

        $name = $user?->name ?? trim((string) $this->ask('Name'));
        $password = (string) $this->secret('Password (12 characters or more)');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            ['name' => ['required', 'max:255'], 'email' => ['required', 'email', 'max:254'], 'password' => ['required', 'min:12', 'max:1024']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if ($password !== (string) $this->secret('Password again')) {
            $this->error('The passwords do not match.');

            return self::FAILURE;
        }

        $user ??= new User(['email' => $email]);
        $user->forceFill([
            'name' => $name,
            'password' => $password,
            'is_super_admin' => true,
            'status' => 'active',
        ])->save();

        $this->info("Super Admin ready: {$email}");

        return self::SUCCESS;
    }
}
