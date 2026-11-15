<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use LogicException;

/**
 * One line of the points ledger (system plan 15; docs/REWARDS.md): points for
 * one person, tied to the logged action that earned them, or the reversal of
 * an earlier line. App\Rewards\Points is the only writer. Append only.
 */
class PointsLine extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'points_ledger';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['points' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The points ledger is append only.'));
        static::deleting(fn () => throw new LogicException('The points ledger is append only.'));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function entry(): BelongsTo
    {
        return $this->belongsTo(ActivityEntry::class, 'activity_id');
    }

    /** The line this one takes back. */
    public function reverses(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reverses_id');
    }

    /** The line that took this one back, if any. */
    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_id');
    }

    public function isReversal(): bool
    {
        return $this->reverses_id !== null;
    }
}
