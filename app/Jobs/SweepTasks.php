<?php

namespace App\Jobs;

use App\Work\Tasks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The work routing sweep (Tasks::sweep, docs/WORK.md): tasks whose card was
 * decided elsewhere end, old claims go back to the open board, and tasks that
 * waited too long are flagged. Queued by the schedule every 15 minutes.
 */
class SweepTasks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function handle(): void
    {
        Tasks::sweep();
    }
}
