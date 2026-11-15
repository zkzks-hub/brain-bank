<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One visitor question and the advisor's checked answer (docs/ADVISOR.md).
 * Lives in the public database.
 */
class AdvisorMessage extends Model
{
    public const STATUSES = [
        'running' => 'Being answered',
        'answered' => 'Answered',
        'partial' => 'Answered in part',
        'not_answered' => 'Not answered',
        'handoff' => 'Handed to a colleague',
        'failed' => 'Could not be answered',
    ];

    /** Statuses whose question the published information did not (fully) answer. */
    public const UNANSWERED = ['partial', 'not_answered'];

    public const RATINGS = ['up' => 'Helpful', 'down' => 'Not helpful'];

    public const UPDATED_AT = null;

    protected $connection = 'public';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'answer' => 'array', 'sources' => 'array', 'products' => 'array', 'removed' => 'array',
            'turn' => 'integer', 'cost' => 'float', 'ms' => 'integer', 'rated_at' => 'datetime', 'done_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AdvisorConversation::class, 'conversation_id');
    }
}
