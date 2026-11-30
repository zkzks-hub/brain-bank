<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product family as the company's site names it (docs/CATALOG.md). Made the
 * first time the site sends the family; points at the latest complete export
 * (what the pipeline reads) and at the latest export of any state.
 */
class CatalogFamily extends Model
{
    public const CHECK_STATUSES = ['queued' => 'Waiting to be checked', 'running' => 'Being checked', 'done' => 'Checked', 'failed' => 'Check failed'];

    public const SOURCES_STATUSES = ['queued' => 'Waiting to list the sources', 'running' => 'Listing the sources', 'done' => 'Sources listed', 'failed' => 'Listing the sources failed'];

    /**
     * A check or a listing still queued or running after this many minutes is
     * taken as stuck (its worker was stopped): it can be started again.
     */
    public const STUCK_MINUTES = 10;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'sources_at' => 'datetime', 'reading_paused_at' => 'datetime', 'defect_counts' => 'array', 'defects' => 'integer', 'products_with_defects' => 'integer'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function currentExport(): BelongsTo
    {
        return $this->belongsTo(CatalogExport::class, 'current_export_id');
    }

    public function latestExport(): BelongsTo
    {
        return $this->belongsTo(CatalogExport::class, 'latest_export_id');
    }

    /** The site started an export of this family: make or update the family. */
    public static function started(CatalogExport $export): self
    {
        $family = static::query()->firstOrNew(['tenant_id' => $export->tenant_id, 'slug' => $export->family_slug]);
        $family->fill(['name' => $export->family_name, 'site_term_id' => $export->family_site_id, 'latest_export_id' => $export->id])->save();

        return $family;
    }

    /** An export of this family is complete: it becomes the one the pipeline reads, and waits for its check. */
    public static function completed(CatalogExport $export): self
    {
        $family = static::started($export);
        $family->forceFill(['current_export_id' => $export->id, 'check_status' => 'queued', 'check_error' => null,
            'sources_status' => 'queued', 'sources_error' => null])->save();

        return $family;
    }

    /** The defect check is queued or running and not yet taken as stuck. */
    public function checkIsBusy(): bool
    {
        return self::busy($this->check_status) && ! $this->checkIsStuck();
    }

    /** The defect check is still queued or running after STUCK_MINUTES. */
    public function checkIsStuck(): bool
    {
        return self::busy($this->check_status) && $this->isStale();
    }

    /** Someone stopped the reading of this family's sources (step 4) and nobody resumed it yet. */
    public function readingIsPaused(): bool
    {
        return $this->reading_paused_at !== null;
    }

    /** The sources are being listed and the listing is not yet taken as stuck. */
    public function sourcesAreBusy(): bool
    {
        return self::busy($this->sources_status) && ! $this->sourcesAreStuck();
    }

    /** The listing of the sources is still queued or running after STUCK_MINUTES. */
    public function sourcesAreStuck(): bool
    {
        return self::busy($this->sources_status) && $this->isStale();
    }

    private static function busy(?string $status): bool
    {
        return in_array($status, ['queued', 'running'], true);
    }

    /** Both steps write to this row, so its last change is the newest sign of progress. */
    private function isStale(): bool
    {
        return ! $this->updated_at || $this->updated_at->lte(now()->subMinutes(self::STUCK_MINUTES));
    }

    /** True when the defect report shown belongs to the current export. */
    public function reportIsCurrent(): bool
    {
        return $this->check_status === 'done' && $this->current_export_id && $this->checked_export_id === $this->current_export_id;
    }
}
