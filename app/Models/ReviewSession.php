<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One sitting of one person in the review app (system plan B4; docs/KNOWLEDGE.md
 * "Review app, part 1"): at most App\Knowledge\Review::MAX_CARDS cards or
 * MAX_SECONDS of work, over the whole queue or one family.
 */
class ReviewSession extends Model
{
    public const END_REASONS = [
        'cards' => 'Enough cards for one session',
        'time' => 'Ten minutes of work',
        'empty' => 'Nothing left to review',
        'stopped' => 'Ended by the reviewer',
        'idle' => 'Left open',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['on_behalf' => 'boolean', 'shown_at' => 'datetime', 'started_at' => 'datetime', 'last_at' => 'datetime', 'ended_at' => 'datetime',
            'decided' => 'integer', 'seconds' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /** Whole minutes of work, at least one once a card was decided. */
    public function minutes(): int
    {
        return $this->seconds > 0 ? max(1, (int) round($this->seconds / 60)) : 0;
    }
}
