<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One decision in a review session (system plan B4 and 7, "every card decision
 * with before and after"). Never edited, except to mark it undone.
 */
class Review extends Model
{
    public const UPDATED_AT = null;

    public const ACTIONS = [
        'approve' => 'Approved',
        'correct' => 'Corrected',
        'reject' => 'Not true',
        'internal' => 'Kept internal',
        'forward' => 'Forwarded',
        'skip' => 'Skipped',
    ];

    /** Decisions that settle the card (the rest leave it waiting). */
    public const SETTLING = ['approve', 'correct', 'reject', 'internal'];

    /** How the card reached the reviewer. */
    public const REACH = [
        'topic' => 'In their topics',
        'given' => 'Given to them',
        'outside' => 'Outside department',
        'behalf' => 'On the company\'s behalf',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'fast' => 'boolean', 'seconds' => 'integer', 'undone_at' => 'datetime', 'created_at' => 'datetime'];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(ReviewSession::class, 'review_session_id');
    }

    public function label(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }
}
