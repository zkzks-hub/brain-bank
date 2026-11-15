<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Runs past its one-second limit (QueueWorkerTest). */
class SlowJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 1;

    public int $tries = 1;

    public function handle(): void
    {
        sleep(6);
    }
}
