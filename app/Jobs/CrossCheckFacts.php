<?php

namespace App\Jobs;

use App\Knowledge\CrossCheck;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Build the facts of a company's due products (CrossCheck::work: new products
 * start for CrossCheck::WINDOW seconds), then queue itself again while more
 * are due. One waiting job per company at a time; a schedule every ten
 * minutes picks up anything left (docs/KNOWLEDGE.md, part 2).
 */
class CrossCheckFacts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = CrossCheck::JOB_TIMEOUT;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (CrossCheck::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
