<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;

/** A link to set a new password (single use, 60 minutes). */
class PasswordResetLink extends TextMail implements ShouldQueue
{
    public function __construct(public string $name, public string $link) {}

    protected function subjectLine(): string
    {
        return 'Set a new password for '.config('app.name');
    }

    protected function textView(): string
    {
        return 'mail.password-reset';
    }
}
