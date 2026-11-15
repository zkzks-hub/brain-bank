<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The drafting of a family's questions (tier B; docs/KNOWLEDGE.md, part 3):
 * one AI request per question, each answer checked against the facts it
 * names before it becomes a card. One row per family; drafting again
 * starts it over.
 */
class Draft extends Model
{
    public const STATUSES = [
        'queued' => 'Waiting to be drafted',
        'running' => 'Being drafted',
        'done' => 'Drafted',
        'failed' => 'Drafting failed',
        'waiting' => 'Waiting for AI',
    ];

    /** Why an answer was not kept. */
    public const REASONS = [
        'empty' => 'Empty answer',
        'no_fact' => 'Names no fact',
        'unknown_fact' => 'Names a fact it was not given',
        'number_missing' => 'Has a figure that is not in its facts',
        'repeat' => 'Says the same as another answer',
        'extra' => 'More answers than a question takes',
    ];

    /** Answers kept per question at most (architecture doc section 5: two to four drafted statements). */
    public const MAX_ANSWERS = 4;

    /** A question that fails is tried this many times in all, this many minutes apart. */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'plan' => 'array', 'notes' => 'array', 'next_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
            'questions_done' => 'integer', 'facts' => 'integer', 'found' => 'integer', 'kept' => 'integer', 'dropped' => 'integer', 'attempts' => 'integer',
        ];
    }

    public function busy(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }
}
