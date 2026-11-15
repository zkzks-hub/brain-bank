<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

/*
| Hostinger cron runs "php artisan schedule:run" every minute (docs/SETUP.md).
| Tasks run inside that process (Schedule::call), not as child processes, so
| they do not depend on proc_open being allowed. The queue has its own cron
| line (php artisan brainbank:work), so no task here may be slow.
*/

// Proof of life for brainbank:check.
Schedule::call(fn () => Cache::forever('brainbank:scheduler:last-run', now()->toIso8601String()))
    ->everyMinute()
    ->name('heartbeat');

// Heavy work (imports, extraction, embeddings, publishing) is queued on the
// database queue and worked by its own cron line, "php artisan brainbank:work"
// (app/Console/Commands/Work.php). Never here: a job past its time limit ends
// the process that runs it, and that must not be the scheduler.

// Expired cache rows and failed jobs older than 30 days (app/Support/Cleanup.php).
Schedule::call(fn () => \App\Support\Cleanup::run())
    ->hourly()
    ->name('cleanup')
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
