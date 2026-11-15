<?php

namespace App\Jobs;

use App\Knowledge\WeeklyEmails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Note the weekly emails due now and queue one SendWeeklyEmail each
 * (WeeklyEmails::plan). Queued by the schedule every 15 minutes
 * (docs/KNOWLEDGE.md "Review app, part 4").
 */
class PlanWeeklyEmails implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function handle(): void
    {
        WeeklyEmails::plan();
    }
}
