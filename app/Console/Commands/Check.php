<?php

namespace App\Console\Commands;

use App\Auth\SignIn;
use App\Models\User;
use App\Support\Deploy;
use App\Support\Release;
use App\Support\Health;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Setup checks for the hosting. Prints no secrets. */
class Check extends Command
{
    protected $signature = 'brainbank:check';

    protected $description = 'Check the setup: settings file, databases, folders, migrations, scheduler, queue worker, alerts, Super Admin';

    private bool $ok = true;

    public function handle(): int
    {
        $env = $this->laravel->environmentFilePath();
        $this->line('PHP '.PHP_VERSION.', '.config('app.name').', environment '.app()->environment());
        $this->check('Settings file outside the web root', is_file($env), $env);
        $this->check('Application key is set', filled(config('app.key')));
        $this->check('Sessions are stored encrypted', (bool) config('session.encrypt'), config('session.encrypt') ? '' : 'remove SESSION_ENCRYPT=false from .env');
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

        $pdf = extension_loaded('zlib') && extension_loaded('iconv');
        $this->check('Datasheets can be read (PHP zlib and iconv)', $pdf, $pdf ? '' : 'turn on zlib and iconv in hPanel, PHP Configuration: PDF text cannot be read without them');

        try {
            $migrated = Schema::hasTable('users');
            $this->check('Tables created (php artisan migrate --force)', $migrated);
            $this->check('Super Admin exists (php artisan brainbank:create-admin)', $migrated && User::where('is_super_admin', true)->exists());
            $this->migrations();
            $last = Health::lastRun('scheduler');
            $this->check('Scheduler ran in the last 5 minutes (cron line 1, schedule:run)', $last && $last->diffInSeconds(now(), true) <= Health::STALE, $last ? 'last run '.$last->toIso8601String() : 'never');
            $this->worker();
            $this->alerts();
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
        $waiting = Health::oldestWaitingSeconds();
        $empty = $waiting === 0 && ! DB::connection(config('queue.connections.database.connection'))->table(config('queue.connections.database.table', 'jobs'))->exists();
        $this->check('No job waiting longer than 10 minutes', $waiting <= Health::QUEUE_STUCK, $empty ? 'queue empty' : 'oldest waiting '.intdiv($waiting, 60).' min');
    }

    /** Whether the deployed code has its tables (quality review M1). */
    private function migrations(): void
    {
        $pending = Deploy::pending();
        $failed = Deploy::failure();
        $detail = $pending ? count($pending).' waiting: '.implode(', ', array_slice($pending, 0, 3)).(count($pending) > 3 ? ', ...' : '') : '';
        if ($failed) {
            $detail .= '; the automatic run failed at '.$failed['at'].': '.$failed['error'].'. Fix the cause, then php artisan migrate --force --isolated';
        } elseif ($pending) {
            $detail .= config('brainbank.auto_migrate') ? '; the next cron minute runs them' : '; automatic migration is off: php artisan migrate --force --isolated';
        }
        $this->check('Database matches the code (no migration waiting)', $pending === [], $detail);

        // Expected: a cron run that started while a deploy wrote its files (App\Support\Release).
        if ($last = Release::lastInterruption()) {
            $this->line('<comment>NOTE</comment> Deploys interrupted '.$last['count'].' '.($last['count'] === 1 ? 'run' : 'runs').', the last at '.$last['at'].' ('.$last['where'].'): '.$last['error']
                .'. Expected while a deploy writes its files; nothing to do unless it happens with no deploy.');
        }
    }

    /** Where alert emails go (quality review M2), and the optional outside check. */
    private function alerts(): void
    {
        $admins = User::where('is_super_admin', true)->where('status', 'active')->count();
        $mailer = (string) config('mail.default');
        if (in_array($mailer, ['log', 'array'], true)) {
            $this->line("<comment>NOTE</comment> Alert emails are not sent (MAIL_MAILER={$mailer}): they only reach the log. Set up email (docs/SETUP.md step 8).");
        } else {
            $this->check('Alert emails go to the active Super Admins', $admins > 0, "{$admins} by {$mailer}");
        }

        $state = Cache::get(Health::STATE);
        $mail = is_array($state) ? ($state['mail'] ?? null) : null;
        if (is_array($mail)) {
            $this->line('<info>OK  </info> Last alert email: '.$mail['at'].', "'.$mail['subject'].'"'.(($mail['failed'] ?? 0) > 0 ? ', <error>'.$mail['failed'].' could not be sent</error> (see the log)' : ', sent to '.($mail['sent'] ?? 0)));
        }

        $url = config('brainbank.ping_url');
        if (Health::pingUrlValid($url)) {
            $this->line('<info>OK  </info> Outside check pinged every minute ('.parse_url($url, PHP_URL_HOST).')');
        } elseif (filled($url)) {
            $this->check('Outside check address (BRAINBANK_PING_URL)', false, 'must be a full https:// address');
        } else {
            $this->line('<comment>NOTE</comment> No outside check: if both cron lines or the whole server stop, nobody is told. Set BRAINBANK_PING_URL (docs/SETUP.md, Alerts).');
        }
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
