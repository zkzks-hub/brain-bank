<?php

namespace App\Jobs;

use App\Knowledge\Extractor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Read a company's queued sources (Extractor::work: new steps start for
 * Extractor::WINDOW seconds), then queue itself again while more are due.
 * One waiting job per company at a time; a schedule every ten minutes picks
 * up parts that wait for their next try (docs/KNOWLEDGE.md).
 */
class ExtractStatements implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Extractor::JOB_TIMEOUT;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (Extractor::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
