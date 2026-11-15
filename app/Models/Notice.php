<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a person's bell (docs/WORK.md "Part 2"). Written by
 * App\Work\Notices from an activity log entry (or a digest's summary), once
 * per person and event (unique key). Its link is an address inside the app,
 * opened through /notifications/{id}, which marks it read and opens the
 * notice's company first.
 */
class Notice extends Model
{
    public const UPDATED_AT = null;

    /** Email states: bell only, waiting for the next email, emailed, or dropped because it waited too long. */
    public const MAIL = ['none', 'waiting', 'sent', 'late'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime', 'emailed_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeUnread(Builder $query): void
    {
        $query->whereNull('read_at');
    }

    public function isRead(): bool
    {
        return $this->read_at !== null;
    }
}
