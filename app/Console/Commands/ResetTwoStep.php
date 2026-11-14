<?php

namespace App\Console\Commands;

use App\Auth\SignIn;
use App\Models\ActivityEntry;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * For a lost phone without recovery codes: turns two-step verification off
 * for one account and ends its sessions. Accounts that need it are asked to
 * set it up again at their next sign-in. Logged as a system action.
 */
class ResetTwoStep extends Command
{
    protected $signature = 'brainbank:reset-two-step {email}';

    protected $description = 'Turn off two-step verification for one account (lost phone)';

    public function handle(): int
    {
        $user = User::where('email', SignIn::normalise($this->argument('email')))->first();
        if (! $user) {
            $this->error('No account with that email.');

            return self::FAILURE;
        }

        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_step' => null])->save();
        $ended = SignIn::endSessions($user);
        ActivityEntry::record('access.two_step_reset', subject: $user, after: ['account' => $user->email]);

        $this->info("Two-step verification is off for {$user->email}; {$ended} session(s) ended.");

        return self::SUCCESS;
    }
}
