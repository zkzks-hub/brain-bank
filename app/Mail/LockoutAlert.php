<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * To the Super Admin, at most once a day per account and reason: the account
 * was locked out again and again ("repeated"), or its code step was locked
 * after wrong two-step codes, so someone may know its password ("codes").
 */
class LockoutAlert extends TextMail implements ShouldQueue
{
    public function __construct(public string $name, public string $email, public int $lockouts, public string $reason = 'repeated') {}

    protected function subjectLine(): string
    {
        return $this->reason === 'codes'
            ? "Wrong two-step codes locked sign-in: {$this->email}"
            : "Repeated sign-in lockouts: {$this->email}";
    }

    protected function textView(): string
    {
        return 'mail.lockout-alert';
    }
}
