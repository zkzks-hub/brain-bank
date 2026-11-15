<?php

namespace App\Mail;

use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;

/** To the account owner: two-step verification moved to a new phone (queued). */
class TwoStepMoved extends TextMail implements ShouldQueue
{
    public function __construct(public string $name, public DateTimeInterface $at) {}

    protected function subjectLine(): string
    {
        return 'Two-step verification moved to a new phone';
    }

    protected function textView(): string
    {
        return 'mail.two-step-moved';
    }
}
