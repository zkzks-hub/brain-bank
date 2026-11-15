<?php

namespace App\Jobs;

use App\Knowledge\Adding;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Split the texts people of a company added (Adding::work: new texts start
 * for Adding::WINDOW seconds), then queue itself again while more are due.
 * One waiting job per company; a schedule every minute picks up texts whose
 * retry is due (docs/KNOWLEDGE.md "Review app, part 2").
 */
class SplitAddedText implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Adding::JOB_TIMEOUT;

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
        if (Adding::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
