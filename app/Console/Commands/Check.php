<?php

namespace App\Console\Commands;

use App\Auth\SignIn;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Setup checks for the hosting. Prints no secrets. */
class Check extends Command
{
    protected $signature = 'brainbank:check';

    protected $description = 'Check the setup: settings file, databases, folders, scheduler, queue worker, Super Admin';

    private bool $ok = true;

    public function handle(): int
    {
        $env = $this->laravel->environmentFilePath();
        $this->line('PHP '.PHP_VERSION.', '.config('app.name').', environment '.app()->environment());
        $this->check('Settings file outside the web root', is_file($env), $env);
        $this->check('Application key is set', filled(config('app.key')));
        $debugOk = ! config('app.debug') || ! app()->isProduction();
        $this->check('Debug is off in production', $debugOk, $debugOk ? '' : 'set APP_DEBUG=false');

        foreach (['core', 'public'] as $name) {
            try {
                $db = DB::connection($name);
                $version = $db->selectOne('select version() as v')->v;
                $this->check("Database {$name}", true, $db->getDatabaseName().', '.$version);
            } catch (Throwable $e) {
                $this->check("Database {$name}", false, class_basename($e).': cannot connect');
            }
        }

        foreach ([storage_path('framework/sessions'), storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $dir) {
            $this->check('Writable '.str_replace(base_path().'/', '', $dir), is_writable($dir));
        }

        try {
            $migrated = Schema::hasTable('users');
            $this->check('Tables created (php artisan migrate --force)', $migrated);
            $this->check('Super Admin exists (php artisan brainbank:create-admin)', $migrated && User::where('is_super_admin', true)->exists());
            $last = Cache::get('brainbank:scheduler:last-run');
            $this->check('Scheduler ran in the last 5 minutes (cron line 1, schedule:run)', $last && now()->diffInMinutes($last, true) <= 5, $last ? "last run {$last}" : 'never');
            $this->worker();
            $this->addresses();
        } catch (Throwable $e) {
            $this->check('Tables', false, class_basename($e));
        }

        return $this->ok ? self::SUCCESS : self::FAILURE;
    }

    /** The queue worker's own cron line, its time limits, and the oldest job still waiting. */
    private function worker(): void
    {
        $run = Cache::get(Work::HEARTBEAT);
        $at = is_array($run) ? ($run['at'] ?? null) : null;
        $this->check('Queue worker ran in the last 5 minutes (cron line 2, brainbank:work)', $at && now()->diffInMinutes($at, true) <= 5, $at ? "last run {$at}" : 'never');
        if (is_array($run)) {
            $this->check('Job time limits enforced (PHP pcntl and posix in the cron PHP)', (bool) ($run['limits'] ?? false),
                ($run['limits'] ?? false) ? 'PHP '.($run['php'] ?? '?') : 'PHP '.($run['php'] ?? '?').' lacks pcntl or posix: a hung job blocks the queue');
        }

        // Waiting: not taken, or taken by a worker that ended before retry_after.
        $queue = config('queue.connections.database');
        $oldest = DB::connection($queue['connection'] ?? null)->table($queue['table'] ?? 'jobs')
            ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', now()->getTimestamp() - (int) ($queue['retry_after'] ?? 90)))
            ->where('available_at', '<=', now()->getTimestamp())->min('available_at');
        $waiting = $oldest ? now()->getTimestamp() - (int) $oldest : 0;
        $this->check('No job waiting longer than 10 minutes', $waiting <= 600, $oldest ? 'oldest waiting '.intdiv($waiting, 60).' min' : 'queue empty');
    }

    /** Whether visitor addresses (used by the sign-in limits) are read the right way (quality review M7). */
    private function addresses(): void
    {
        $proxies = (array) config('trustedproxy.proxies');
        $seen = Cache::get(SignIn::PROXY_SEEN);
        if ($proxies) {
            $this->line('<info>OK  </info> Visitor addresses read through the listed proxies  ('.implode(', ', $proxies).')');
        } elseif (is_array($seen)) {
            $this->line('<comment>NOTE</comment> A sign-in on '.($seen['at'] ?? '?').' came from '.($seen['address'] ?? '?')
                .' with a forwarded address. If that is your host\'s proxy or CDN, set TRUSTED_PROXIES to its addresses; if it is not, ignore this.');
        } else {
            $this->line('<info>OK  </info> Visitor addresses: no proxy seen at sign-in (compare an address on your Security page with your own)');
        }
    }

    private function check(string $label, bool $passed, string $detail = ''): void
    {
        $this->ok = $this->ok && $passed;
        $this->line(($passed ? '<info>OK  </info> ' : '<error>FAIL</error> ').$label.($detail !== '' ? "  ({$detail})" : ''));
    }
}
