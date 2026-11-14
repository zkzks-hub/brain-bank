<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A product as the site sent it in one export. The small columns are for
 * lists and checks; the full fields are in catalog_item_bodies, loaded only
 * when needed (docs/DATA-AT-SCALE.md rule 4).
 */
class CatalogItem extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['site_modified_at' => 'datetime'];
    }

    public function export(): BelongsTo
    {
        return $this->belongsTo(CatalogExport::class, 'catalog_export_id');
    }

    public function body(): HasOne
    {
        return $this->hasOne(CatalogItemBody::class);
    }
}
