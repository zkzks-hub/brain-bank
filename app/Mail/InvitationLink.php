<?php

namespace App\Mail;

/** The invitation to join a company (single use, 72 hours). */
class InvitationLink extends TextMail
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
