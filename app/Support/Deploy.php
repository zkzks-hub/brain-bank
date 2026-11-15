<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * New code must not serve anyone before its migrations have run (quality
 * review M1). Hostinger pulls the deploy branch the moment the Build workflow
 * publishes it; until the tables match, HoldDuringUpdate answers every request
 * with a short "updating" page, the worker takes no jobs, and the next cron run
 * (scheduler or worker, whichever comes first) runs `migrate --force`.
 *
 * Every request compares the names of the migration files on disk with a
 * marker written the last time they were all found in the migrations table:
 * one directory listing and one small file read, no database. Only when the
 * names differ (a deploy brought a new migration) is the database asked.
 *
 * A migration that fails is not tried again by itself: it may have done half
 * its work, and MySQL cannot undo table changes. The Super Admin is told
 * (App\Support\Health) and runs it by hand once the cause is fixed.
 */
final class Deploy
{
    /** Cache key: the failed automatic run, for brainbank:check and the alert mail. */
    public const FAILED = 'brainbank:deploy:failed';

    /** Cache key: the last automatic run that applied migrations. */
    public const LAST_RUN = 'brainbank:deploy:last-run';

    /** The marker file, in bootstrap/cache (written by the app, kept across deploys). */
    public static ?string $marker = null;

    /** Names of the migration files on disk (the folders `migrate` reads), sorted. */
    public static function files(): array
    {
        $names = [];
        foreach (array_unique([database_path('migrations'), ...app('migrator')->paths()]) as $dir) {
            foreach (glob(rtrim($dir, '/').'/*.php') ?: [] as $path) {
                $names[] = basename($path, '.php');
            }
        }
        sort($names, SORT_STRING);

        return array_values(array_unique($names));
    }

    public static function fingerprint(): string
    {
        return hash('sha256', implode("\n", self::files()));
    }

    /**
     * True when every migration on disk has run. Fast path: the marker matches
     * the files. Throws when the database cannot be read and the marker does
     * not match (the caller decides what that means).
     */
    public static function isCurrent(): bool
    {
        $fingerprint = self::fingerprint();
        if (@file_get_contents(self::markerPath()) === $fingerprint) {
            return true;
        }

        if (self::pending() !== []) {
            return false;
        }

        self::remember($fingerprint);

        return true;
    }

    /** Migrations on disk that have not run, oldest first. */
    public static function pending(): array
    {
        $repository = app('migration.repository');
        if (! $repository->repositoryExists()) {
            return self::files();
        }

        return array_values(array_diff(self::files(), $repository->getRan()));
    }

    /**
     * Run pending migrations, from cron (routes/console.php and brainbank:work).
     * Returns true when the tables match the code afterwards. Never throws.
     */
    public static function migrate(): bool
    {
        try {
            if (self::isCurrent()) {
                return true;
            }
        } catch (Throwable $e) {
            Log::error('Deploy: cannot read the migrations table', ['exception' => $e]);

            return false;
        }

        $fingerprint = self::fingerprint();
        $failed = Cache::get(self::FAILED);
        if (! config('brainbank.auto_migrate') || (is_array($failed) && ($failed['fingerprint'] ?? null) === $fingerprint)) {
            return false;
        }

        $pending = self::pending();
        try {
            // --isolated: one run at a time, also against a migrate typed over SSH with --isolated.
            $code = Artisan::call('migrate', ['--force' => true, '--isolated' => true]);
            if ($code !== 0) {
                throw new \RuntimeException("migrate ended with exit code {$code}");
            }
        } catch (Throwable $e) {
            Cache::forever(self::FAILED, [
                'fingerprint' => $fingerprint,
                'at' => now()->toIso8601String(),
                'pending' => $pending,
                'error' => class_basename($e).': '.mb_substr(trim(strtok($e->getMessage(), "\n") ?: ''), 0, 300),
            ]);
            Log::error('Deploy: migrate failed', ['exception' => $e, 'pending' => $pending]);

            return false;
        }

        // Another run held the lock: it finishes, the next minute confirms.
        if (! self::isCurrent()) {
            return false;
        }

        Cache::forever(self::LAST_RUN, ['at' => now()->toIso8601String(), 'migrations' => $pending]);

        return true;
    }

    /** The failed automatic run while the code still waits for its tables, else null. */
    public static function failure(): ?array
    {
        $failed = Cache::get(self::FAILED);

        return is_array($failed) && ($failed['fingerprint'] ?? null) === self::fingerprint() ? $failed : null;
    }

    /** Forget the marker (tests, or after restoring a database). */
    public static function forget(): void
    {
        @unlink(self::markerPath());
    }

    private static function remember(string $fingerprint): void
    {
        Cache::forget(self::FAILED);
        $path = self::markerPath();
        // Atomic: a request never reads half a marker.
        $tmp = $path.'.'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $fingerprint) !== false && ! @rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    private static function markerPath(): string
    {
        return self::$marker ?? app()->bootstrapPath('cache/schema-current');
    }
}
