<?php

namespace App\Jobs;

use App\Publishing\PublicCopy;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Take out of a company's public copy every fact that may no longer be shown
 * (App\Publishing\PublicCopy::withdraw; docs/PUBLISHING.md). Queued after
 * decisions on many facts at once, and by the sweep every five minutes.
 */
class WithdrawPublicFacts implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public int $tries = 20;

    public int $uniqueFor = 600;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (PublicCopy::withdraw($this->tenantId, wait: 0) === null) {
            $this->release(30);
        }
    }
}
