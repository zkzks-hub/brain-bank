<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Plain-text account emails. Text only: no images, no tracking, links that
 * work in every mail client. Each subclass names its subject and view.
 */
abstract class TextMail extends Mailable
{
    use Queueable, SerializesModels;

    abstract protected function subjectLine(): string;

    abstract protected function textView(): string;

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine());
    }

    public function content(): Content
    {
        return new Content(text: $this->textView());
    }
}
