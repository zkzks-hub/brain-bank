<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's notification run for one period (a local date, or an ISO week
 * for weekly digests; docs/WORK.md "Part 2"): the weekly summary and the
 * board news are written, then the waiting notifications are emailed. The row
 * is made before the work, so a period runs once even when the schedule
 * runs twice.
 */
class NoticeDigest extends Model
{
    public const STATUSES = [
        'queued' => 'Being sent',
        'sent' => 'Sent',
        'nothing' => 'Nothing new to send',
        'failed' => 'Could not be sent',
        'late' => 'Not sent: the background work was stopped for too long',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['notices' => 'integer', 'attempts' => 'integer', 'sent_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
