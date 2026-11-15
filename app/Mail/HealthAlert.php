<?php

namespace App\Mail;

/**
 * To the Super Admins, from App\Support\Health: background work stopped, works
 * again, or errors piled up. Sent at once, never queued (the queue may be what
 * stopped), so this class must not implement ShouldQueue. The text view
 * prints values raw: it is text/plain, where HTML escaping would show entities.
 *
 * Problem lists are key => [title, sentence]; $open is key => title of what
 * stays open without news in this email.
 */
class HealthAlert extends TextMail
{
    public function __construct(
        public array $new,
        public array $reminders,
        public array $resolved,
        public array $events,
        public array $notes,
        public array $open = [],
    ) {}

    public function subjectText(): string
    {
        $name = config('app.name');
        foreach ([[$this->new, ''], [$this->reminders, 'Still: ']] as [$list, $prefix]) {
            if ($list) {
                $first = reset($list)[0];
                $more = count($list) - 1;

                return "{$name}: {$prefix}{$first}".($more ? " (+{$more} more)" : '');
            }
        }
        if ($this->events) {
            return "{$name}: errors in the last hour";
        }
        if ($this->resolved) {
            return "{$name}: ".reset($this->resolved)[0].(count($this->resolved) > 1 ? ' (+'.(count($this->resolved) - 1).' more)' : '');
        }

        return "{$name}: background work was stopped";
    }

    protected function subjectLine(): string
    {
        return $this->subjectText();
    }

    protected function textView(): string
    {
        return 'mail.health-alert';
    }
}
