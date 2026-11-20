<?php

namespace App\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * Hourly (routes/console.php): expired rows of the database cache (sign-in and
 * connector rate limits, old locks), which Laravel only deletes when the same
 * key is read again, failed jobs older than FAILED_JOB_HOURS (quality
 * review M3), and network addresses and browsers in the activity log older
 * than the privacy limit (App\Support\Retention, review M6), old
 * notifications (App\Work\Notices::prune), and messages past their company's
 * period (App\Chat\Messages::prune, docs/MESSAGES.md). Works in batches
 * so no single statement holds a table long.
 */
final class Cleanup
{
    public const FAILED_JOB_HOURS = 720;

    private const BATCH = 5000;

    private const MAX_BATCHES = 20;

    /** @return array{cache: int, locks: int, addresses: int, notices: int, advisor: int, messages: int} */
    public static function run(): array
    {
        $store = config('cache.stores.database');
        $now = now()->getTimestamp();
        $cache = self::expired(DB::connection($store['connection'] ?? null)->table($store['table'] ?? 'cache'), $now);
        $locks = self::expired(DB::connection($store['lock_connection'] ?? $store['connection'] ?? null)->table($store['lock_table'] ?? 'cache_locks'), $now);

        Artisan::call('queue:prune-failed', ['--hours' => self::FAILED_JOB_HOURS]);

        return ['cache' => $cache, 'locks' => $locks, 'addresses' => Retention::run(),
            'notices' => \App\Work\Notices::prune(),
            // Advisor conversations past their retention (docs/ADVISOR.md); the public database may be out of reach.
            'advisor' => rescue(fn () => \App\Advisor\Records::prune(), 0),
            // Messages past their company's period (docs/MESSAGES.md "How long messages are kept").
            'messages' => \App\Chat\Messages::prune()];
    }

    private static function expired($table, int $now): int
    {
        $deleted = 0;
        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $n = (clone $table)->where('expiration', '<=', $now)->limit(self::BATCH)->delete();
            $deleted += $n;
            if ($n < self::BATCH) {
                break;
            }
        }

        return $deleted;
    }
}
