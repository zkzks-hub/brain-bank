<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One publish batch (docs/PUBLISHING.md): the differences between the
 * company's approved public facts and its public copy, prepared, signed,
 * published and, while it is the latest, rolled back. App\Publishing\Batches
 * is the only writer.
 */
class PublishBatch extends Model
{
    /** status => [label, chip colour (null: plain), icon]. */
    public const STATUSES = [
        'prepared' => ['Waiting for a signature', 'warning', 'clock'],
        'signed' => ['Signed, publishing soon', 'info', 'check'],
        'publishing' => ['Publishing', 'info', 'clock'],
        'published' => ['Published', 'success', 'check-circle'],
        'failed' => ['Publishing failed', 'danger', 'alert-triangle'],
        'stale' => ['Out of date', null, 'alert-circle'],
        'discarded' => ['Discarded', null, 'x'],
        'rolling_back' => ['Rolling back', 'info', 'undo'],
        'rolled_back' => ['Rolled back', null, 'undo'],
    ];

    /** A batch in one of these is the company's open batch: only one at a time. */
    public const OPEN = ['prepared', 'signed', 'publishing', 'failed', 'rolling_back'];

    /** The background job works on it. */
    public const WORKING = ['signed', 'publishing', 'rolling_back'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'published_at' => 'datetime', 'rolled_back_at' => 'datetime', 'number' => 'integer',
            'added' => 'integer', 'changed' => 'integer', 'removed' => 'integer', 'more' => 'integer', 'skipped' => 'integer',
            'restored' => 'integer', 'left_out' => 'integer'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(PublishItem::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(PublishPolicy::class, 'publish_policy_id');
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function signer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'signed_by');
    }

    public function roller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rolled_back_by');
    }

    public function label(): string
    {
        return self::STATUSES[$this->status][0] ?? $this->status;
    }

    /** The chip's classes, for example "chip chip-success". */
    public function chip(): string
    {
        $colour = self::STATUSES[$this->status][1] ?? null;

        return 'chip'.($colour ? ' chip-'.$colour : '');
    }

    public function icon(): string
    {
        return self::STATUSES[$this->status][2] ?? 'info';
    }

    public function size(): int
    {
        return $this->added + $this->changed + $this->removed;
    }
}
