<?php

namespace App\Jobs;

use App\Knowledge\Drafter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Draft a company's queued family questions (Drafter::work: new questions
 * start for Drafter::WINDOW seconds), then queue itself again while more are
 * due. One waiting job per company; a schedule every ten minutes picks up
 * questions waiting for their next try (docs/KNOWLEDGE.md, part 3).
 */
class DraftAnswers implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = Drafter::JOB_TIMEOUT;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public int $tenantId) {}

    public function uniqueId(): string
    {
        return (string) $this->tenantId;
    }

    public function handle(): void
    {
        if (Drafter::work($this->tenantId)) {
            self::dispatch($this->tenantId);
        }
    }
}
