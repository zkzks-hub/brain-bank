<?php

namespace App\Jobs;

use App\Publishing\Batches;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Publish a signed batch to the public database, or roll back one
 * (App\Publishing\Batches::work; docs/PUBLISHING.md). When another write to
 * the company's public copy is running, it waits and tries again.
 */
class PublishBatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public int $tries = 20;

    public function __construct(public int $batchId) {}

    public function handle(): void
    {
        if (! Batches::work($this->batchId)) {
            $this->release(30);
        }
    }
}
