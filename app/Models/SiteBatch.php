<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change batch for the company's site (docs/SITE-SYNC.md): the products
 * whose public facts differ from what the site shows. The site pulls it, a
 * person on the site applies it, and can undo the latest one.
 * App\Publishing\SiteSync is the only writer.
 */
class SiteBatch extends Model
{
    /** status => [label, chip colour (null: plain), icon]. */
    public const STATUSES = [
        'ready' => ['Waiting for the site', 'warning', 'clock'],
        'applying' => ['Being applied on the site', 'info', 'clock'],
        'applied' => ['Applied on the site', 'success', 'check-circle'],
        'undoing' => ['Being undone on the site', 'info', 'undo'],
        'undone' => ['Undone on the site', null, 'undo'],
        'replaced' => ['Replaced by a newer batch', null, 'x'],
    ];

    /** The site is working on it: no new batch is prepared until it ends. */
    public const WORKING = ['applying', 'undoing'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['full' => 'boolean', 'number' => 'integer', 'products_set' => 'integer', 'products_cleared' => 'integer',
            'facts' => 'integer', 'facts_removed' => 'integer', 'more' => 'integer', 'public_batch' => 'integer',
            'written' => 'integer', 'missing' => 'integer', 'restored' => 'integer', 'left_out' => 'integer',
            'started_at' => 'datetime', 'applied_at' => 'datetime', 'undo_started_at' => 'datetime', 'undone_at' => 'datetime'];
    }

    public function preparer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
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

    public function products(): int
    {
        return $this->products_set + $this->products_cleared;
    }
}
