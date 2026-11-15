<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Writes a file, so a test in another process can see the job ran (QueueWorkerTest). */
class TouchFileJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $path) {}

    public function handle(): void
    {
        file_put_contents($this->path, 'ran');
    }
}
