<?php

namespace App\Support;

use App\Console\Commands\Work;
use App\Mail\HealthAlert;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Tells the Super Admins by email when background work stops, and again when
 * it works again (quality review M2). The two cron lines watch each other: the
 * scheduler checks the worker and the worker checks the scheduler, so one of
 * them stopping is always noticed. Both stopping, or the whole server, needs
 * an outside check (config brainbank.ping_url, docs/SETUP.md "Alerts").
 *
 * Problems (open until they clear; reminded once a day):
 *   scheduler  cron line 1 has not run for STALE seconds
 *   worker     cron line 2 has not run for STALE seconds
 *   queue      a job has waited QUEUE_STUCK seconds although the worker runs
 *   update     a deploy's migrations failed, or wait for a manual migrate
 * Events (at most one email per EVENTS_EVERY seconds, the first one at once):
 *   errors     exceptions the app reported (server errors, job errors)
 *   failed     jobs that failed after all their tries
 *
 * Alert emails are sent at once, never queued: the queue may be what stopped.
 */
final class Health
{
    public const STALE = 300;

    public const QUEUE_STUCK = 600;

    public const REMIND_AFTER = 86400;

    public const EVENTS_EVERY = 3600;

    /** Cache key of the scheduler's heartbeat (an ISO time). The worker's is Work::HEARTBEAT. */
    public const SCHEDULER = 'brainbank:scheduler:last-run';

    /** Cache key: open problems, the event window and the last alert email. */
    public const STATE = 'brainbank:health:state';

    public const ERROR_COUNT = 'brainbank:health:errors';

    public const ERROR_LATEST = 'brainbank:health:errors-latest';

    private const TITLES = [
        'scheduler' => ['The scheduler stopped', 'The scheduler runs again'],
        'worker' => ['The background worker stopped', 'The background worker runs again'],
        'queue' => ['Background jobs are waiting', 'Background jobs move again'],
        'update' => ['An update could not finish', 'The update finished'],
    ];

    private const NAMES = ['scheduler' => 'scheduler (cron line 1, schedule:run)', 'worker' => 'background worker (cron line 2, brainbank:work)'];

    /** When the scheduler or the worker last started a run, or null. */
    public static function lastRun(string $process): ?CarbonImmutable
    {
        $value = Cache::get($process === 'worker' ? Work::HEARTBEAT : self::SCHEDULER);
        $at = is_array($value) ? ($value['at'] ?? null) : $value;

        return is_string($at) && $at !== '' ? rescue(fn () => CarbonImmutable::parse($at), null, false) : null;
    }

    /** One scheduler minute (routes/console.php): heartbeat, pending migrations, the watch, the outside ping. */
    public static function schedulerMinute(): void
    {
        $previous = self::lastRun('scheduler');
        Cache::forever(self::SCHEDULER, now()->toIso8601String());
        Deploy::migrate();
        self::watch('scheduler', $previous);
        self::ping();
    }

    /**
     * The problems right now, as key => [title, sentence]. $skip leaves keys
     * out (a process that just started does not judge the other one yet).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function problems(array $skip = []): array
    {
        $problems = [];
        foreach (['scheduler', 'worker'] as $process) {
            if (in_array($process, $skip, true)) {
                continue;
            }
            $at = self::lastRun($process);
            if (! $at || $at->diffInSeconds(now(), true) > self::STALE) {
                $problems[$process] = [self::TITLES[$process][0], 'The '.self::NAMES[$process].' '.($at ? 'has not run since '.self::time($at) : 'has never run').'.'
                    .($process === 'worker' ? ' Emails, defect checks and source fetches wait until it runs.' : ' Hourly clean-up, retries and updates wait until it runs.')
                    .' Check the line in hPanel, Advanced, Cron Jobs.'];
            }
        }

        if (! in_array('queue', $skip, true) && ! isset($problems['worker'])) {
            $waiting = self::oldestWaitingSeconds();
            if ($waiting > self::QUEUE_STUCK) {
                $problems['queue'] = [self::TITLES['queue'][0], 'A background job has waited '.intdiv($waiting, 60).' minutes although the worker runs: a job may hang, or there is more work than one minute takes.'];
            }
        }

        if (! in_array('update', $skip, true)) {
            if ($failed = Deploy::failure()) {
                $problems['update'] = [self::TITLES['update'][0], 'The database changes of the last deploy failed at '.self::time(CarbonImmutable::parse($failed['at'])).': '.$failed['error']
                    .'. Everyone sees the "updating" page. Fix the cause, then run php artisan migrate --force --isolated over SSH.'];
            } elseif (! config('brainbank.auto_migrate') && ! Deploy::isCurrent()) {
                $problems['update'] = ['An update waits for migrate', 'The last deploy has database changes and automatic migration is off. Everyone sees the "updating" page until you run php artisan migrate --force --isolated over SSH.'];
            }
        }

        return $problems;
    }

    /**
     * Compare the problems with the last run and email what changed. Called
     * every minute by both cron lines; one at a time, the other skips. $self
     * is the caller, $previous its own heartbeat before this run.
     */
    public static function watch(string $self, ?CarbonImmutable $previous): void
    {
        $lock = Cache::lock('brainbank:health:watch', 60);
        if (! $lock->get()) {
            return;
        }

        try {
            self::evaluate($self, $previous);
        } catch (Throwable $e) {
            Log::error('Health: watch failed', ['exception' => $e]);
        } finally {
            $lock->release();
        }
    }

    private static function evaluate(string $self, ?CarbonImmutable $previous): void
    {
        $now = CarbonImmutable::now();
        $other = $self === 'worker' ? 'scheduler' : 'worker';

        // After a stop of its own, a process does not judge the other one yet:
        // both may just be starting again after the same outage.
        $restarted = ! $previous || $previous->diffInSeconds($now, true) > self::STALE;
        $skip = $restarted ? [$other, 'queue'] : [];

        $state = Cache::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $state += ['open' => [], 'events_from' => $now->toIso8601String(), 'events_mailed' => null, 'mail' => null];

        $problems = self::problems($skip);
        $new = $reminders = $resolved = $notes = $events = [];

        foreach ($problems as $key => $problem) {
            $row = $state['open'][$key] ?? null;
            if (! $row) {
                $state['open'][$key] = ['since' => $now->toIso8601String(), 'mailed' => $now->toIso8601String(), 'title' => $problem[0]];
                $new[$key] = $problem;
            } elseif (CarbonImmutable::parse($row['mailed'])->diffInSeconds($now, true) >= self::REMIND_AFTER) {
                $state['open'][$key]['mailed'] = $now->toIso8601String();
                $reminders[$key] = [$problem[0], $problem[1].' (Open since '.self::time(CarbonImmutable::parse($row['since'])).'.)'];
            }
        }

        foreach ($state['open'] as $key => $row) {
            if (! isset($problems[$key]) && ! in_array($key, $skip, true)) {
                $resolved[$key] = [self::TITLES[$key][1] ?? 'Fixed: '.($row['title'] ?? $key), 'Open from '.self::time(CarbonImmutable::parse($row['since'])).' to '.self::time($now).'.'];
                unset($state['open'][$key]);
            }
        }

        // Both lines stopped together (or the server did): nobody could tell at the time.
        if ($previous && $restarted && ! isset($resolved[$self])) {
            $notes[] = 'The '.self::NAMES[$self].' did not run from '.self::time($previous).' to '.self::time($now).'. It runs again now.';
        }

        $due = ! $state['events_mailed'] || CarbonImmutable::parse($state['events_mailed'])->diffInSeconds($now, true) >= self::EVENTS_EVERY;
        if ($due) {
            $events = self::events(CarbonImmutable::parse($state['events_from']));
            if ($events) {
                $state['events_from'] = $now->toIso8601String();
                $state['events_mailed'] = $now->toIso8601String();
            }
        }

        if ($new || $reminders || $resolved || $notes || $events) {
            $mail = new HealthAlert($new, $reminders, $resolved, $events, $notes,
                array_map(fn ($row) => $row['title'] ?? '', array_diff_key($state['open'], $new, $reminders)));
            $state['mail'] = self::send($mail) + ['at' => $now->toIso8601String(), 'subject' => $mail->subjectText()];
        }

        // The Super Admins' bell too (docs/WORK.md "Part 2"); the email above is the alert itself.
        $stamp = $now->format('YmdHi');
        foreach ($new as $key => $problem) {
            \App\Work\Notices::backgroundWork((string) $problem[0], (string) $problem[1], "problem:{$key}:{$stamp}");
        }
        if ($events) {
            \App\Work\Notices::backgroundWork('Errors or failed background jobs', mb_substr(implode(' ', $events), 0, 300), "events:{$stamp}");
        }

        Cache::forever(self::STATE, $state);
    }

    /**
     * Errors and failed jobs since $from, as lines; counters reset.
     *
     * @return list<string>
     */
    private static function events(CarbonImmutable $from): array
    {
        $lines = [];
        $errors = (int) Cache::get(self::ERROR_COUNT, 0);
        if ($errors > 0) {
            $latest = (array) Cache::get(self::ERROR_LATEST, []);
            $lines[] = $errors.' '.($errors === 1 ? 'error' : 'errors').' since '.self::time($from).'. Latest: '
                .implode('; ', array_map(fn ($e) => ($e['class'] ?? '?').' at '.($e['file'] ?? '?').' ('.($e['where'] ?? '?').', '.($e['at'] ?? '?').')', array_slice($latest, 0, 3)))
                .'. Details are in storage/logs.';
            Cache::decrement(self::ERROR_COUNT, $errors);
            Cache::forget(self::ERROR_LATEST);
        }

        $failed = DB::connection(config('queue.failed.database'))->table(config('queue.failed.table', 'failed_jobs'))
            ->where('failed_at', '>', $from->toDateTimeString())->pluck('payload');
        if ($failed->isNotEmpty()) {
            $names = $failed->map(fn ($payload) => class_basename((string) (json_decode((string) $payload, true)['displayName'] ?? 'job')))->countBy()->sortDesc();
            $lines[] = $failed->count().' background '.($failed->count() === 1 ? 'job' : 'jobs').' failed after all tries since '.self::time($from).': '
                .$names->map(fn ($n, $name) => $n > 1 ? "{$name} ×{$n}" : $name)->implode(', ').'. They are in the failed_jobs table for 30 days.';
        }

        return $lines;
    }

    /** @return array{sent: int, failed: int} */
    private static function send(HealthAlert $mail): array
    {
        $sent = $failed = 0;
        User::query()->where('is_super_admin', true)->where('status', 'active')->pluck('email')->each(function (string $email) use ($mail, &$sent, &$failed) {
            try {
                Mail::to($email)->send(clone $mail);
                $sent++;
            } catch (Throwable $e) {
                $failed++;
                Log::error('Health: alert email could not be sent', ['exception' => $e]);
            }
        });
        if ($sent + $failed === 0) {
            Log::warning('Health: no active Super Admin to email: '.$mail->subjectText());
        }

        return ['sent' => $sent, 'failed' => $failed];
    }

    /**
     * Called for every exception the app reports (bootstrap/app.php). Never
     * throws. False when a deploy caused it (App\Support\Release): it is then
     * logged as a warning and not counted, and Laravel does not log it again.
     */
    public static function recordError(Throwable $e): bool
    {
        try {
            // Route names, never paths: a path can hold an invitation or reset token.
            $route = app()->bound('request') ? request()->route() : null;
            $name = $route?->getName();
            $where = $route ? ($name && ! str_starts_with($name, 'generated::') ? $name : 'unnamed route') : (app()->runningInConsole() ? 'background' : 'web');

            if (Release::interrupted($e)) {
                Release::record($e, $where);

                return false;
            }

            Cache::add(self::ERROR_COUNT, 0);
            Cache::increment(self::ERROR_COUNT);
            $latest = (array) Cache::get(self::ERROR_LATEST, []);
            array_unshift($latest, [
                'class' => class_basename($e),
                'file' => ltrim(str_replace(base_path(), '', $e->getFile()), '/').':'.$e->getLine(),
                'where' => $where,
                'at' => now()->format('H:i'),
            ]);
            Cache::forever(self::ERROR_LATEST, array_slice($latest, 0, 5));
        } catch (Throwable) {
            // The cache is the database; when it is down the log has the error.
        }

        return true;
    }

    /** Proof of life for an outside cron monitor (config brainbank.ping_url). */
    public static function ping(): void
    {
        $url = config('brainbank.ping_url');
        if (! self::pingUrlValid($url)) {
            return;
        }

        try {
            Http::connectTimeout(3)->timeout(5)->withoutRedirecting()->get($url);
        } catch (Throwable $e) {
            Log::warning('Health: outside check ping failed: '.class_basename($e));
        }
    }

    public static function pingUrlValid(mixed $url): bool
    {
        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    /** Seconds the oldest waiting job has waited (0: none). Taken by a worker that ended before retry_after counts as waiting. */
    public static function oldestWaitingSeconds(): int
    {
        $queue = config('queue.connections.database');
        $now = now()->getTimestamp();
        $oldest = DB::connection($queue['connection'] ?? null)->table($queue['table'] ?? 'jobs')
            ->where(fn ($q) => $q->whereNull('reserved_at')->orWhere('reserved_at', '<=', $now - (int) ($queue['retry_after'] ?? 90)))
            ->where('available_at', '<=', $now)->min('available_at');

        return $oldest ? max(0, $now - (int) $oldest) : 0;
    }

    /**
     * For the Super Admin's pages: what is open, plus a cron line that stopped
     * while nobody could tell (both lines down). Two cache reads; never throws.
     *
     * @return list<string>
     */
    public static function banner(): array
    {
        try {
            $state = Cache::get(self::STATE);
            $titles = array_map(fn ($row) => $row['title'] ?? '', is_array($state) ? ($state['open'] ?? []) : []);
            foreach (['scheduler', 'worker'] as $process) {
                $at = self::lastRun($process);
                if (! isset($titles[$process]) && (! $at || $at->diffInSeconds(now(), true) > self::STALE)) {
                    $titles[$process] = self::TITLES[$process][0];
                }
            }

            return array_values(array_filter($titles));
        } catch (Throwable) {
            return [];
        }
    }

    public static function time(CarbonImmutable $at): string
    {
        return $at->utc()->format('Y-m-d H:i').' UTC';
    }
}
