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

// Site connector clean-up (docs/CONNECTOR.md): request ids older than the
// signature window are forgotten, and exports with no chunk for a day fail.
Schedule::call(fn () => \App\Connector\Housekeeping::run())
    ->hourly()
    ->name('connector-housekeeping')
    ->withoutOverlapping(10);

// Outside sources still waiting (a fetch that failed once, a host allowed while
// the queue was idle) get another round every hour (docs/CATALOG.md).
Schedule::call(fn () => \App\Models\CatalogSource::query()->where('status', 'waiting')->where('origin', 'outside')
    ->distinct()->pluck('tenant_id')->each(fn ($tenant) => \App\Jobs\FetchSources::dispatch((int) $tenant)))
    ->hourly()
    ->name('source-fetch-retry')
    ->withoutOverlapping(10);
