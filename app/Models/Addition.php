<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Text a person of the company added about a product family (system plan B5,
 * switch R2; docs/KNOWLEDGE.md "Review app, part 2"). AI splits it into
 * statements; each must quote the text. The person keeps the ones that say
 * what they meant and sends them for review as cards.
 */
class Addition extends Model
{
    public const STATUSES = [
        'queued' => 'Waiting to be read',
        'running' => 'Being read',
        'ready' => 'Ready for you to check',
        'sent' => 'Sent for review',
        'discarded' => 'Discarded',
        'failed' => 'Could not be read',
        'waiting' => 'Waiting for AI',
    ];

    /** Still being read: the screen checks again. */
    public const BUSY = ['queued', 'running'];

    /** A reading that fails is tried this many times in all, this many minutes apart (a person waits for it). */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = 1;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'next_at' => 'datetime', 'ready_at' => 'datetime', 'sent_at' => 'datetime',
            'found' => 'integer', 'kept' => 'integer', 'dropped' => 'integer', 'sent' => 'integer', 'attempts' => 'integer',
        ];
    }

    public function busy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function statements(): HasMany
    {
        return $this->hasMany(AdditionStatement::class)->orderBy('position');
    }
}
