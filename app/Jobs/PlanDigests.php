<?php

namespace App\Jobs;

use App\Work\Digests;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Queue the notification runs due now, one SendDigest each (Digests::plan).
 * Queued by the schedule every 15 minutes (docs/WORK.md "Part 2").
 */
class PlanDigests implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function handle(): void
    {
        Digests::plan();
    }
}
