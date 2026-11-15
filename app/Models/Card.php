<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One thing a person reviews (system plan 5.3 and 13; docs/KNOWLEDGE.md,
 * part 3): a fact whose sources disagree, a claim only the site's product
 * page makes, or a drafted answer to a family question. Its topic decides who
 * it reaches (App\Knowledge\Routing); its lane orders the queue.
 */
class Card extends Model
{
    public const KINDS = [
        'conflict' => 'Sources disagree',
        'draft' => 'Drafted answer',
        'claim' => 'Only the product page says it',
    ];

    /** Queue order (architecture doc section 6, step 7): conflicts first, ties before the ones a rank decided, then drafts, then claims. */
    public const LANES = [
        1 => 'Sources of the same rank disagree',
        2 => 'Sources disagree',
        3 => 'Drafted answers',
        4 => 'Claims of the product page',
    ];

    public const STATUSES = [
        'open' => 'Waiting for review',
        'changed' => 'Changed since it was made',
        'done' => 'Reviewed',
        'retired' => 'No longer needed',
    ];

    /** The states that are in a queue. */
    public const WAITING = ['open', 'changed'];

    /** The topic of a claim, by the kind of its fact. */
    public const CLAIM_TOPICS = ['spec' => 'T1', 'application' => 'T2', 'limitation' => 'T3', 'compatibility' => 'T7', 'other' => 'T7'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opened_at' => 'datetime', 'reviewed_at' => 'datetime', 'assigned_at' => 'datetime', 'lane' => 'integer'];
    }

    public function fact(): BelongsTo
    {
        return $this->belongsTo(Fact::class);
    }

    public function cardFacts(): HasMany
    {
        return $this->hasMany(CardFact::class);
    }

    public function scopeWaiting(Builder $query): void
    {
        $query->whereIn('status', self::WAITING);
    }

    /** In queue order. */
    public function scopeQueued(Builder $query): void
    {
        $query->orderBy('lane')->orderBy('id');
    }
}
