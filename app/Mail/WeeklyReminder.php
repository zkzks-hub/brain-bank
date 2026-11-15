<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Headers;

/**
 * The weekly email of the review app (App\Knowledge\WeeklyEmails): the cards
 * waiting in one company, about how long they take, and a single-use sign-in
 * link. Sent from its own queued job (SendWeeklyEmail), which makes the link,
 * so the link is never stored in the queue. Mail apps get a one-click
 * unsubscribe (RFC 8058) to the same signed address as the link in the text.
 */
class WeeklyReminder extends TextMail
{
    /**
     * @param  list<array{name: string, cards: int, conflicts: int}>  $families
     */
    public function __construct(
        public string $name,
        public string $company,
        public int $cards,
        public int $minutes,
        public array $families,
        public ?string $link,
        public bool $twoStep,
        public string $reviewUrl,
        public string $when,
        public string $profileUrl,
        public string $stopUrl,
    ) {}

    protected function subjectLine(): string
    {
        $cards = $this->cards === 1 ? '1 card waits' : number_format($this->cards).' cards wait';

        return "{$cards} for you in {$this->company} (about {$this->minutes} min)";
    }

    protected function textView(): string
    {
        return 'mail.weekly-reminder';
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            'List-Unsubscribe' => '<'.$this->stopUrl.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Auto-Submitted' => 'auto-generated',
        ]);
    }
}
