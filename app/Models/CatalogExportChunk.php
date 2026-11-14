<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One received chunk of an export, with a hash of its body: a chunk sent again must be the same. */
class CatalogExportChunk extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
