<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The invitation to join a company (single use, 72 hours). Queued so a slow
 * mail server never holds the page; encrypted in the queue because it
 * carries the link.
 */
class InvitationLink extends TextMail implements ShouldBeEncrypted, ShouldQueue
{
    public function __construct(public string $name, public string $company, public string $level, public string $link) {}

    protected function subjectLine(): string
    {
        return "You are invited to {$this->company} on ".config('app.name');
    }

    protected function textView(): string
    {
        return 'mail.invitation';
    }
}
