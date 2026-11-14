<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Hostinger cron runs "php artisan schedule:run" every minute (docs/SETUP.md).
| Tasks run inside that process (Schedule::call), not as child processes, so
| they do not depend on proc_open being allowed.
*/

// Proof of life for brainbank:check.
Schedule::call(fn () => Cache::forever('brainbank:scheduler:last-run', now()->toIso8601String()))
    ->everyMinute()
    ->name('heartbeat');

// Heavy work (imports, extraction, embeddings, publishing) is queued on the
// database queue and worked here: at most 50 seconds per minute, one worker.
Schedule::call(fn () => Artisan::call('queue:work', [
    'connection' => 'database',
    '--stop-when-empty' => true,
    '--max-time' => 50,
    '--tries' => 3,
    '--timeout' => 45,
]))
    ->everyMinute()
    ->name('queue-worker')
    ->withoutOverlapping(10);
