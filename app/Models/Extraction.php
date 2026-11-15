<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One reading of one source copy for one product (docs/KNOWLEDGE.md): the text
 * is read in parts, one AI request each, and every statement found goes
 * through the quote check.
 */
class Extraction extends Model
{
    public const STATUSES = [
        'queued' => 'Waiting to be read',
        'running' => 'Being read',
        'done' => 'Read',
        'skipped' => 'Nothing to read',
        'failed' => 'Reading failed',
        'waiting' => 'Waiting for AI',
    ];

    /** A part that fails is tried again this many times in all, this many minutes apart. */
    public const ATTEMPTS = 3;

    public const RETRY_MINUTES = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'next_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime', 'partial' => 'boolean',
            'parts' => 'integer', 'parts_done' => 'integer', 'found' => 'integer', 'verified' => 'integer',
            'dropped' => 'integer', 'attempts' => 'integer', 'plan' => 'array',
        ];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CatalogSource::class, 'catalog_source_id');
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(CatalogSnapshot::class, 'catalog_snapshot_id');
    }
}
