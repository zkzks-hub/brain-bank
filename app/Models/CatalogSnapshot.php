<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One stored copy of a source, on the tenant_files disk (docs/CATALOG.md). Never changed after it is made. */
class CatalogSnapshot extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fetched_at' => 'datetime', 'bytes' => 'integer', 'http_status' => 'integer'];
    }

    /** File name offered on download. */
    public function downloadName(CatalogSource $source): string
    {
        $ext = match (true) {
            str_contains($this->mime, 'pdf') => 'pdf',
            str_contains($this->mime, 'html') => 'html',
            default => 'txt',
        };

        return $source->kind.'-'.$source->site_id.'-'.$this->fetched_at->format('Y-m-d').'-'.substr($this->sha256, 0, 8).'.'.$ext;
    }
}
