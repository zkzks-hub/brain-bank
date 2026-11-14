<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;

/** To the Super Admin: one account was locked out again and again. */
class LockoutAlert extends TextMail implements ShouldQueue
{
    public function __construct(public string $name, public string $email, public int $lockouts) {}

    protected function subjectLine(): string
    {
        return "Repeated sign-in lockouts: {$this->email}";
    }

    protected function textView(): string
    {
        return 'mail.lockout-alert';
    }
}
