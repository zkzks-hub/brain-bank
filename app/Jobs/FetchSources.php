<?php

namespace App\Jobs;

use App\Catalog\Sources;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Fetch a company's waiting outside sources (new fetches start for
 * Sources::FETCH_WINDOW seconds), then queue itself again while more are due.
 * One waiting job per company at a time.
 */
class FetchSources implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (Sources::fetchDue($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
