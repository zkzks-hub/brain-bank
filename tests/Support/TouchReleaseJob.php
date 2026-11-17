<?php

namespace Tests\Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** Rewrites a release marker while the worker runs, as a deploy without migrations would (DeployInterruptionTest). */
class TouchReleaseJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $path) {}

    public function handle(): void
    {
        file_put_contents($this->path, 'new release');
    }
}
