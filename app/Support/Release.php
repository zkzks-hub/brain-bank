<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A deploy replaces the code under processes that are running. Hostinger
 * clones the deploy branch afresh and writes the whole tree into the document
 * root one file at a time, over a few seconds. A cron run that starts in the
 * same minute (both lines start at :00) can reach for a file in that moment
 * and find it missing ("include(...): Failed to open stream"), half written
 * (a ParseError) or still empty (class not found). The run dies, the next
 * minute runs the new code, and a job that died is tried again as usual.
 *
 * Such an error is expected, so it does not count toward the Super Admin's
 * error email: it is logged as a warning and shown by brainbank:check. Only
 * for SETTLE seconds after a deploy landed, and only for these three kinds of
 * error, so a deploy that really lacks a file still alerts once that window
 * has passed. The worker also stops taking jobs when a deploy lands
 * (App\Console\Commands\Work), so it never mixes old and new code for long.
 */
final class Release
{
    /** Seconds after a deploy landed in which a missing or half-written code file is the deploy's doing. */
    public const SETTLE = 120;

    /** Cache key: how many runs a deploy interrupted, and the last one (for brainbank:check). */
    public const INTERRUPTED = 'brainbank:deploy:interrupted';

    /**
     * Files every deploy writes at its start: the hosting's fresh clone of the
     * repository, and the release stamp the Build workflow ships. Tests set this.
     *
     * @var list<string>|null
     */
    public static ?array $markers = null;

    /** When the running code's deploy landed (Unix time), or null when no marker exists (development). */
    public static function landedAt(): ?int
    {
        $newest = null;
        foreach (self::$markers ?? [base_path('.git/HEAD'), app()->bootstrapPath('cache/release')] as $path) {
            clearstatcache(true, $path);
            $time = @filemtime($path);
            if ($time !== false && ($newest === null || $time > $newest)) {
                $newest = $time;
            }
        }

        return $newest;
    }

    /** True while a deploy that landed less than SETTLE seconds ago may still be writing files. */
    public static function settling(): bool
    {
        $landed = self::landedAt();

        return $landed !== null && now()->getTimestamp() - $landed < self::SETTLE;
    }

    /**
     * True for the errors a code file that is missing, half written or empty
     * causes, here or in an exception it wraps (a view, a job).
     */
    public static function isCodeFileError(Throwable $e): bool
    {
        for ($depth = 0; $e !== null && $depth < 5; $e = $e->getPrevious(), $depth++) {
            if ($e instanceof \ParseError) {
                return true;
            }
            $message = $e->getMessage();
            if ($e instanceof \ErrorException && preg_match('/^(include|require)(_once)?\(.*\): Failed to open stream/i', $message)) {
                return true;
            }
            if ($e instanceof \Error && preg_match('/^(Class|Interface|Trait|Enum) "[^"]+" not found$/', $message)) {
                return true;
            }
        }

        return false;
    }

    /** True when $e is a deploy replacing the code under this process. */
    public static function interrupted(Throwable $e): bool
    {
        return self::isCodeFileError($e) && self::settling();
    }

    /**
     * Count and log an interrupted run (from Health::recordError). Never throws:
     * while files are missing, even the logger may not load.
     */
    public static function record(Throwable $e, string $where): void
    {
        try {
            $detail = mb_substr(str_replace(base_path().DIRECTORY_SEPARATOR, '', trim(strtok($e->getMessage(), "\n") ?: '')), 0, 200);
            $previous = Cache::get(self::INTERRUPTED);
            Cache::forever(self::INTERRUPTED, [
                'count' => (is_array($previous) ? (int) ($previous['count'] ?? 0) : 0) + 1,
                'at' => now()->toIso8601String(),
                'where' => $where,
                'error' => class_basename($e).': '.$detail,
            ]);
            Log::warning("A deploy replaced the code while this ran ({$where}): ".class_basename($e).": {$detail}. Expected during a deploy; the next minute runs the new code.");
        } catch (Throwable) {
            // Nothing more to do: the next minute runs the new code.
        }
    }

    /** The last interrupted run: count, at (ISO time), where, error. Null when there was none. */
    public static function lastInterruption(): ?array
    {
        $last = Cache::get(self::INTERRUPTED);

        return is_array($last) ? $last : null;
    }
}
