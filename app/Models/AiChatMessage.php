<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question in Ask and its answer (docs/ASK.md). Kind "knowledge": from the
 * company's checked knowledge only, each sentence with its sources, checked in
 * code as Test answers are. Kind "general": from outside the knowledge base,
 * only when the company allows it, always labelled so.
 */
class AiChatMessage extends Model
{
    public const KINDS = ['knowledge' => 'From the knowledge base', 'general' => 'Not from the knowledge base'];

    public const STATUSES = [
        'queued' => 'Waiting to be answered',
        'running' => 'Being answered',
        'done' => 'Answered',
        'failed' => 'Could not be answered',
        'waiting' => 'Waiting for AI',
    ];

    public const BUSY = ['queued', 'running'];

    /** An answer that fails is tried this many times in all, this many minutes apart (a person waits for it). */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = 1;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'answered' => 'boolean', 'needs_family' => 'boolean', 'sentences' => 'array', 'removed' => 'array', 'sources' => 'array',
            'next_at' => 'datetime', 'done_at' => 'datetime', 'attempts' => 'integer',
        ];
    }

    public function busy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function chat(): BelongsTo
    {
        return $this->belongsTo(AiChat::class, 'ai_chat_id');
    }

    public function asked(): BelongsTo
    {
        return $this->belongsTo(AskedQuestion::class, 'asked_question_id');
    }
}
