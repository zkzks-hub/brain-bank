<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One unit of work with an owner (system plan 13.1; docs/WORK.md): a review
 * card someone forwarded, sent to the open board or assigned, or an open
 * question the knowledge cannot answer yet. The owner is a person, a
 * department or the open board. App\Work\Tasks is the only writer.
 */
class Task extends Model
{
    public const KINDS = [
        'card' => 'Review card',
        'question' => 'Open question',
    ];

    public const STATES = [
        'open' => 'Waiting for someone to claim it',
        'held' => 'Someone has it',
        'done' => 'Done',
        'cancelled' => 'No longer needed',
    ];

    /** The states of a live task. */
    public const ACTIVE = ['open', 'held'];

    public const OWNERS = [
        'person' => 'A person',
        'department' => 'A department',
        'board' => 'The open board',
    ];

    public const HELD_VIA = [
        'claim' => 'Claimed',
        'forward' => 'Forwarded',
        'assign' => 'Assigned',
    ];

    public const END_REASONS = [
        'answered' => 'Answered',
        'decided_elsewhere' => 'Decided on the knowledge desk or by someone else',
        'card_gone' => 'The card is no longer needed',
        'gap_closed' => 'The question was answered',
        'gap_dismissed' => 'Marked as not a gap',
        'withdrawn' => 'The person who asked took it back',
        'given_back' => 'Given back to the topic\'s people',
        'undone' => 'The decision that made it was undone',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'forwards' => 'integer', 'due_on' => 'date', 'owned_at' => 'datetime', 'escalated_at' => 'datetime',
            'flagged_at' => 'datetime', 'ended_at' => 'datetime',
        ];
    }

    public function card(): BelongsTo
    {
        return $this->belongsTo(Card::class);
    }

    public function gap(): BelongsTo
    {
        return $this->belongsTo(Gap::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'owner_department_id');
    }

    public function finisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'done_by');
    }

    public function isActive(): bool
    {
        return in_array($this->state, self::ACTIVE, true);
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereIn('state', self::ACTIVE);
    }

    /** Past its due date (a date in the company's day: the platform's time zone). */
    public function isOverdue(): bool
    {
        return $this->isActive() && $this->due_on !== null && $this->due_on->lt(today());
    }

    /** Who has it, in words. */
    public function ownerLabel(): string
    {
        return match ($this->owner_type) {
            'person' => $this->holder?->name ?? 'A person',
            'department' => $this->department?->name ?? 'A department',
            default => 'The open board',
        };
    }

    public static function key(string $kind, int $id): string
    {
        return $kind.':'.$id;
    }
}
