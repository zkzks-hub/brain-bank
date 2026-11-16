<?php

namespace App\Console\Commands;

use App\Support\Deploy;
use App\Support\Health;
use App\Support\Release;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

/**
 * The background worker (docs/SETUP.md, cron line 2, every minute). Works the
 * database queue in this process for up to MAX_TIME seconds and stops when it
 * is empty. It runs apart from schedule:run on purpose: when a job passes its
 * time limit, Laravel ends the process that runs it, and that must never be
 * the scheduler (quality review H1).
 *
 * At most two run at once: a run starts a job until MAX_TIME and a job lasts
 * at most JOB_TIMEOUT_CEILING, so a run ends before the next-but-one starts.
 * The database queue hands each job to one worker only.
 *
 * Each run also migrates a fresh deploy (App\Support\Deploy) and watches the
 * scheduler (App\Support\Health). While a deploy waits for its migrations
 * the run takes no job, and a deploy that lands during a run ends it after
 * the current job: new code never works a job on old tables, and a run never
 * works on with a mix of old and new code (App\Support\Release).
 */
class Work extends Command
{
    /** Seconds a run keeps taking new jobs. */
    public const MAX_TIME = 50;

    /** Time limit for a job that names none (queued mail). */
    public const TIMEOUT = 45;

    /** No job may name a longer limit (tests/Feature/QueueWorkerTest.php). */
    public const JOB_TIMEOUT_CEILING = 50;

    public const TRIES = 3;

    /** Megabytes a run may grow by before it stops taking new jobs. */
    public const MEMORY_GROWTH = 128;

    /** Cache key of the last run, read by brainbank:check. */
    public const HEARTBEAT = 'brainbank:worker:last-run';

    protected $signature = 'brainbank:work';

    protected $description = 'Work the background queue for up to 50 seconds (cron, every minute)';

    public function handle(): int
    {
        $previous = Health::lastRun('worker');
        Cache::forever(self::HEARTBEAT, [
            'at' => now()->toIso8601String(),
            'php' => PHP_VERSION,
            'limits' => self::limitsEnforced(),
        ]);

        $ready = Deploy::migrate();
        Health::watch('worker', $previous);
        if (! $ready) {
            $this->line('Held: a deploy waits for its database changes (php artisan brainbank:check).');

            return self::SUCCESS;
        }

        // A deploy that lands during this run: finish the current job, take no other.
        // New migrations, or new code without them: the next minute starts on the new code.
        $fingerprint = Deploy::fingerprint();
        $release = Release::landedAt();
        $landed = function () use ($fingerprint, $release) {
            if (Deploy::fingerprint() === $fingerprint && Release::landedAt() === $release) {
                return true;
            }
            $this->laravel['queue.worker']->shouldQuit = true;

            return false;
        };
        Queue::looping($landed);
        Queue::after(fn () => $landed());

        return $this->call('queue:work', [
            'connection' => 'database',
            '--stop-when-empty' => true,
            '--max-time' => self::MAX_TIME,
            '--timeout' => self::TIMEOUT,
            '--tries' => self::TRIES,
            '--memory' => self::memoryCap(),
        ]);
    }

    /**
     * The memory (MB) at which the run stops taking jobs, for Laravel's --memory:
     * MEMORY_GROWTH above what the run already uses, and under PHP's own
     * memory_limit, so a run that grows stops between jobs instead of PHP
     * ending it inside one.
     */
    public static function memoryCap(): int
    {
        $cap = (int) ceil(memory_get_usage(true) / 1048576) + self::MEMORY_GROWTH;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit > 0 ? max(1, min($cap, (int) floor($limit / 1048576 * 0.9))) : $cap;
    }

    /** Laravel enforces job time limits only with these two extensions (SIGALRM). */
    public static function limitsEnforced(): bool
    {
        return extension_loaded('pcntl') && extension_loaded('posix');
    }
}
