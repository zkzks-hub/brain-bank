<?php

namespace App\Console\Commands;

use App\Auth\SignIn;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;

/**
 * Prints a "set a new password" link for one active account, for when email
 * is not set up or does not arrive. Same link as the emailed one: single use,
 * 60 minutes. Logged as a system action.
 */
class PasswordLink extends Command
{
    protected $signature = 'brainbank:password-link {email}';

    protected $description = 'Print a single-use link to set a new password (60 minutes)';

    public function handle(): int
    {
        $user = User::where('email', SignIn::normalise($this->argument('email')))->where('status', 'active')->first();
        if (! $user) {
            $this->error('No active account with that email.');

            return self::FAILURE;
        }

        $token = Password::broker()->createToken($user);
        ActivityEntry::record('access.password_link_created', subject: $user, after: ['account' => $user->email]);

        $this->line(route('password.reset', ['token' => $token, 'email' => $user->email]));

        return self::SUCCESS;
    }
}
