<?php

namespace App\Ai;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The Super Admin's "Try" buttons run inside the page request (quality review
 * M9). This keeps them short and single: the run gets config('ai.try_budget')
 * seconds, under what a web server or proxy lets a request last, and a second
 * press while one runs is refused instead of paying twice.
 */
final class TryGuard
{
    public const BUSY = 'A try is already running here. Wait for its result before you press Try again.';

    /**
     * Runs $try(seconds) unless a try with the same $key is running.
     *
     * @param  Closure(int): TaskRun  $try
     */
    public static function run(string $key, Closure $try): ?TaskRun
    {
        $seconds = self::seconds();
        // The lock outlives the run by a margin, so a run cut short by PHP frees it soon after.
        $lock = Cache::lock('ai-try:'.$key, $seconds + 30);
        if (! $lock->get()) {
            return null;
        }
        try {
            @set_time_limit($seconds + 30);

            return $try($seconds);
        } finally {
            $lock->release();
        }
    }

    public static function seconds(): int
    {
        return max(10, min(60, (int) config('ai.try_budget', 45)));
    }
}
