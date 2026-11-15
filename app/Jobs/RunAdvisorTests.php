<?php

namespace App\Jobs;

use App\Advisor\TestRuns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Answer the questions of a company's advisor test run (TestRuns::work: new
 * questions start for TestRuns::WINDOW seconds), then queue itself again
 * while more are due. One waiting job per company; a schedule every ten
 * minutes picks up a run whose job was lost (docs/ADVISOR.md "Test set and gates").
 */
class RunAdvisorTests implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = TestRuns::JOB_TIMEOUT;

    public int $tries = 1;

    /** A lost job must not block the next one for long. */
    public int $uniqueFor = 60;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (TestRuns::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
