<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One problem the reconcile step found in one product of one export (docs/CATALOG.md). */
class CatalogDefect extends Model
{
    /** Kinds, in the order the report shows them. */
    public const KINDS = [
        'duplicate_code' => 'Duplicate code',
        'missing' => 'Missing field',
        'broken_html' => 'Broken HTML',
        'leftover_markup' => 'Leftover markup',
        'contradiction' => 'Contradictory values',
        'terms' => 'Too many terms',
        'cut' => 'Cut by the connector',
    ];

    public $timestamps = false;

    protected $guarded = ['id'];
}
