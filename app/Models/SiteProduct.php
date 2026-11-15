<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What Brain Bank knows the company's site shows for one product: the public
 * facts the site applied, as written there (docs/SITE-SYNC.md). Only the
 * site's own reports change it. No row: the site shows nothing for it.
 * missing: the site said it no longer has the product (its facts are empty,
 * its hash is that of what was sent, so it is sent again only on a change).
 */
class SiteProduct extends Model
{
    public const CREATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'site_id' => 'integer', 'facts_count' => 'integer', 'missing' => 'boolean', 'batch_number' => 'integer'];
    }
}
