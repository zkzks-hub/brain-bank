<?php

namespace App\Jobs;

use App\Publishing\SiteSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Prepare the company's next change batch for its site when the site shows
 * something other than the public copy (App\Publishing\SiteSync::prepare;
 * docs/SITE-SYNC.md). One waits in the queue per company at a time; a change while it runs queues the next.
 */
class PrepareSiteBatch implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public int $tries = 3;

    public int $uniqueFor = 300;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        SiteSync::prepare($this->tenantId);
    }
}
