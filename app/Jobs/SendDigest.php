<?php

namespace App\Jobs;

use App\Work\Digests;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One person's daily or weekly notification run (Digests::run): the weekly
 * summary, the board news, then the digest email. A mail server that fails
 * is tried again after one and five minutes; the notices then wait for the
 * next digest.
 */
class SendDigest implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = Digests::TRIES;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $digestId) {}

    public function handle(): void
    {
        Digests::run($this->digestId);
    }

    public function failed(?Throwable $error): void
    {
        Digests::failed($this->digestId, $error);
    }
}
