<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;

/** A link to set a new password (single use, 60 minutes). Encrypted in the queue because it carries the link. */
class PasswordResetLink extends TextMail implements ShouldBeEncrypted, ShouldQueue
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
