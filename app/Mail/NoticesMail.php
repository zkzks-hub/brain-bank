<?php

namespace App\Mail;

use Illuminate\Mail\Mailables\Headers;

/**
 * Notifications by email (App\Work\Notices::mail): right away, or as the
 * person's daily or weekly digest. Titles only, each with the address that
 * opens its object behind the sign-in; no knowledge text. Mail apps get a
 * one-click unsubscribe (RFC 8058) to the signed address in the text, which
 * stops the emails and keeps the bell.
 */
class NoticesMail extends TextMail
{
    /**
     * @param  'instant'|'daily'|'weekly'  $kind
     * @param  list<array{title: string, body: ?string, company: ?string, at: string, url: string}>  $lines
     */
    public function __construct(
        public string $name,
        public string $kind,
        public array $lines,
        public int $more,
        public string $bellUrl,
        public string $settingsUrl,
        public string $stopUrl,
        public string $when,
    ) {}

    public function total(): int
    {
        return count($this->lines) + $this->more;
    }

    protected function subjectLine(): string
    {
        $app = (string) config('app.name');
        $total = $this->total();
        $count = $total === 1 ? '1 notification' : number_format($total).' notifications';

        return match ($this->kind) {
            'daily' => "Your {$app} day: {$count}",
            'weekly' => "Your {$app} week: {$count}",
            default => $total === 1 ? $this->lines[0]['title'] : "{$count} in {$app}",
        };
    }

    protected function textView(): string
    {
        return 'mail.notices';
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
