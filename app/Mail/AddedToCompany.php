<?php

namespace App\Mail;

use Illuminate\Contracts\Queue\ShouldQueue;

/** Someone who already has an account was added to another company (queued). */
class AddedToCompany extends TextMail implements ShouldQueue
{
    public function __construct(public string $name, public string $company, public string $level) {}

    protected function subjectLine(): string
    {
        return "You now have access to {$this->company} on ".config('app.name');
    }

    protected function textView(): string
    {
        return 'mail.added-to-company';
    }
}
