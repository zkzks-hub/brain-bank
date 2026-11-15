<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer to a test question (docs/KNOWLEDGE.md "Review app, part 3"):
 * the sources it was given, the sentences that passed the check in code,
 * each citing its sources, the ones removed and why, and the rating.
 */
class TestRun extends Model
{
    public const STATUSES = [
        'queued' => 'Waiting to be answered',
        'running' => 'Being answered',
        'done' => 'Answered',
        'failed' => 'Could not be answered',
        'waiting' => 'Waiting for AI',
    ];

    /** Still being answered: the screen checks again. */
    public const BUSY = ['queued', 'running'];

    /** An answer that fails is tried this many times in all, this many minutes apart (a person waits for it). */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = 1;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'answered' => 'boolean', 'handoff' => 'boolean', 'sentences' => 'array', 'removed' => 'array', 'sources' => 'array',
            'rated_at' => 'datetime', 'next_at' => 'datetime', 'done_at' => 'datetime', 'attempts' => 'integer',
        ];
    }

    public function busy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function question(): BelongsTo
    {
        return $this->belongsTo(TestQuestion::class, 'test_case_id');
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
