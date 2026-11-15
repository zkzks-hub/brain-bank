<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's weekly email from one company, for one week (docs/KNOWLEDGE.md
 * "Review app, part 4"). The row is made before the email is sent, so a week
 * is mailed once even when the schedule runs twice. It keeps the single-use
 * sign-in link of that email: only the sha256 of its token.
 */
class WeeklyEmail extends Model
{
    public const STATUSES = [
        'queued' => 'Being sent',
        'sent' => 'Sent',
        'nothing' => 'Not sent: no cards waited',
        'stopped' => 'Not sent: no longer reviews cards there, or turned it off',
        'failed' => 'Could not be sent',
        'late' => 'Not sent: the background work was stopped for too long',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cards' => 'integer', 'minutes' => 'integer', 'attempts' => 'integer',
            'link_expires_at' => 'datetime', 'link_used_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The sign-in link still works: not used, not replaced or ended, not expired. */
    public function linkUsable(): bool
    {
        return $this->token_hash !== null && $this->link_used_at === null
            && $this->link_expires_at !== null && $this->link_expires_at->isFuture();
    }
}
