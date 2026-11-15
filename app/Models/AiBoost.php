<?php

namespace App\Models;

use App\Ai\Providers;
use App\Ai\Tasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * More effort for one person, above their ceiling (system plan 8.7): for one
 * task or all their AI features, with a reason, an expiry and a cost limit.
 * A member can ask (status requested); the CEO or the Super Admin grants or
 * declines, and can revoke a granted boost. Only the Super Admin can set a
 * model. Requests under a boost do not count toward the person's monthly
 * budget; they count toward the company's cap and the boost's own limit.
 */
class AiBoost extends Model
{
    public const STATUSES = [
        'requested' => 'Asked for',
        'granted' => 'Granted',
        'declined' => 'Declined',
        'revoked' => 'Ended early',
    ];

    /** "Ends in" choices when granting, in hours. */
    public const DURATIONS = [2 => '2 hours', 8 => '8 hours', 24 => '1 day', 72 => '3 days', 168 => '1 week'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost_limit' => 'decimal:2', 'expires_at' => 'datetime', 'decided_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** Granted, not past its expiry. Its cost limit is checked separately (spent()). */
    public function scopeLive(Builder $query): void
    {
        $query->where('status', 'granted')->where('expires_at', '>', now());
    }

    public function isLive(): bool
    {
        return $this->status === 'granted' && $this->expires_at?->isFuture();
    }

    /** US dollars spent under this boost so far. */
    public function spent(): float
    {
        // A Super Admin's try runs under the boost but does not use it up.
        return (float) AiCall::query()->where('ai_boost_id', $this->id)->whereNull('tried_by')->sum('cost');
    }

    public function used(): bool
    {
        return $this->cost_limit !== null && $this->spent() >= (float) $this->cost_limit;
    }

    public function covers(string $task): bool
    {
        return $this->task === null || $this->task === $task;
    }

    public function taskLabel(): string
    {
        return $this->task === null ? 'All their AI features' : (Tasks::ALL[$this->task]['label'] ?? $this->task);
    }

    public function effortLabel(): string
    {
        return Providers::EFFORT[$this->effort] ?? $this->effort;
    }

    public function statusLabel(): string
    {
        if ($this->status === 'granted' && ! $this->isLive()) {
            return 'Ended';
        }

        return self::STATUSES[$this->status] ?? $this->status;
    }
}
