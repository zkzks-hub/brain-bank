<?php

namespace App\Jobs;

use App\Knowledge\Cards;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Build the review cards of every family of a company from its facts, without
 * AI (Cards::tenant). Queued when a cross-check round has built every due
 * product, and by a schedule when facts were checked after the last build
 * (docs/KNOWLEDGE.md, part 3).
 */
class BuildCards implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Cards::JOB_TIMEOUT;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        Cards::tenant($this->tenantId);
    }
}
