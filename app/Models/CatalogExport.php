<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One push of one family from the client site, in numbered chunks
 * (docs/CONNECTOR.md). Receiving until the site finishes it; complete when
 * every chunk and item arrived; failed when it stalls or is replaced.
 * Nothing in an export changes after it is complete.
 */
class CatalogExport extends Model
{
    public const STATUSES = ['receiving' => 'Receiving', 'complete' => 'Complete', 'failed' => 'Failed'];

    /** An export that has had no chunk for this long is marked failed. */
    public const STALE_AFTER_HOURS = 24;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['chunks_expected' => 'integer', 'chunks_received' => 'integer', 'items_expected' => 'integer',
            'items_received' => 'integer', 'last_chunk_at' => 'datetime', 'completed_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(CatalogItem::class);
    }

    public function chunks(): HasMany
    {
        return $this->hasMany(CatalogExportChunk::class);
    }

    /** Chunk numbers that have not arrived yet (1-based). */
    public function missingChunks(): array
    {
        if ($this->chunks_expected === 0) {
            return [];
        }
        $have = CatalogExportChunk::query()->where('tenant_id', $this->tenant_id)
            ->where('catalog_export_id', $this->id)->pluck('number')->map(fn ($n) => (int) $n)->all();

        return array_values(array_diff(range(1, $this->chunks_expected), $have));
    }
}
