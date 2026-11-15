<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing a source says about a product, with its exact quote
 * (docs/KNOWLEDGE.md). Written once by the reading; never edited. Only
 * "verified" rows move on to the cross-check.
 */
class Statement extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = [
        'spec' => 'Specification',
        'application' => 'Application',
        'limitation' => 'Limit',
        'compatibility' => 'Compatibility',
        'other' => 'Other',
    ];

    public const REASONS = [
        'quote_missing' => 'The quote is not in the source',
        'quote_short' => 'The quote is too short to check',
        'value_missing' => 'The value is not in the quote',
        'unit_missing' => 'The unit is not in the quote',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['offset' => 'integer', 'page' => 'integer', 'part' => 'integer'];
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(CatalogSource::class, 'catalog_source_id');
    }

    /** "6 m" style: the value with its unit, when there is one. */
    public function shown(): string
    {
        return $this->unit !== null && $this->unit !== '' ? $this->value.' '.$this->unit : $this->value;
    }
}
