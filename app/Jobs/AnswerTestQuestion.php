<?php

namespace App\Jobs;

use App\Knowledge\Testing;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Answer the test questions people of a company asked (Testing::work: new
 * runs start for Testing::WINDOW seconds), then queue itself again while more
 * are due. One waiting job per company; a schedule every minute picks up runs
 * whose retry is due (docs/KNOWLEDGE.md "Review app, part 3").
 */
class AnswerTestQuestion implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Testing::JOB_TIMEOUT;

    public int $tries = 1;

    /** A person waits: a lost job must not block the next one for long. */
    public int $uniqueFor = 60;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (Testing::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
