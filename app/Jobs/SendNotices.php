<?php

namespace App\Jobs;

use App\Models\User;
use App\Work\Notices;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Email a person who chose "right away" everything that waits for them, in
 * one email (Notices::mail). Queued a minute after a notice, once per person
 * at a time, so events of the same minute travel together. A mail server
 * that fails is tried again; the notices wait meanwhile, and are still on
 * the bell.
 */
class SendNotices implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public int $uniqueFor = 300;

    public function __construct(public int $userId) {}

    public function uniqueId(): string
    {
        return (string) $this->userId;
    }

    public function handle(): void
    {
        $user = User::query()->find($this->userId);
        if (! $user || ! $user->isActive() || Notices::email($user) !== 'instant') {
            return; // the digest (or nothing) takes what waits
        }
        Notices::mail($user, 'instant');
    }
}
