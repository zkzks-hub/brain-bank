<?php

namespace App\Jobs;

use App\Knowledge\Ask;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Answer the questions people of a company asked in Ask (Ask::work: new
 * answers start for Ask::WINDOW seconds), then queue itself again while more
 * are due. One waiting job per company; a schedule every minute picks up
 * answers whose retry is due (docs/ASK.md).
 */
class AnswerAsk implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Ask::JOB_TIMEOUT;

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
        if (Ask::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
