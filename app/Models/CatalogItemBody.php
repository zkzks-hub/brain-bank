<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The full fields of one catalog item, as JSON from the site. */
class CatalogItemBody extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'catalog_item_id';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fields' => 'array'];
    }
}
