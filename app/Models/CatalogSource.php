<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An address that says something about one product (system plan A9): its page
 * on the site, a datasheet, a manufacturer page. Keyed by the product's id on
 * the site, so it survives new exports. docs/CATALOG.md.
 */
class CatalogSource extends Model
{
    public const KINDS = ['page' => 'Product page', 'datasheet' => 'Datasheet', 'manufacturer' => 'Manufacturer page'];

    /**
     * How much the cross-check trusts each kind for a product's specs
     * (architecture doc, risks: "the datasheet outranks the site"): the
     * manufacturer's datasheet, then the manufacturer's page, then our own page.
     */
    public const RANKS = ['datasheet' => 3, 'manufacturer' => 2, 'page' => 1];

    public const STATUSES = [
        'waiting' => 'Waiting',
        'stored' => 'Stored',
        'failed' => 'Failed',
        'blocked' => 'Not on the allowed list',
    ];

    public const ORIGINS = ['site' => 'Sent by the site', 'outside' => 'Fetched by Brain Bank'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_attempt_at' => 'datetime', 'checked_at' => 'datetime', 'snapshots' => 'integer', 'attempts' => 'integer'];
    }

    public function latestSnapshot(): BelongsTo
    {
        return $this->belongsTo(CatalogSnapshot::class, 'latest_snapshot_id');
    }

    public function snapshotHistory(): HasMany
    {
        return $this->hasMany(CatalogSnapshot::class)->orderByDesc('id');
    }

    /** What the screen says about a source still waiting. */
    public function waitingFor(): string
    {
        return $this->origin === 'site' ? 'Waiting for the site to send it' : 'Waiting to be fetched';
    }
}
