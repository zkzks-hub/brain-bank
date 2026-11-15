<?php

namespace App\Jobs;

use App\Knowledge\WeeklyEmails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Send one person's weekly email (WeeklyEmails::send). A mail server that
 * fails is tried again after one and five minutes; then the email is marked
 * as not sent and its link ended.
 */
class SendWeeklyEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 50;

    public int $tries = WeeklyEmails::TRIES;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public int $weeklyEmailId) {}

    public function handle(): void
    {
        WeeklyEmails::send($this->weeklyEmailId);
    }

    public function failed(?Throwable $error): void
    {
        WeeklyEmails::failed($this->weeklyEmailId, $error);
    }
}
