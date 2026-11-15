<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Something the company's knowledge does not cover yet, and where it came
 * from (system plan A11; docs/KNOWLEDGE.md "Knowledge desk, part 3"). Found
 * and closed without AI by App\Knowledge\Gaps; a person may dismiss one.
 */
class Gap extends Model
{
    public const KINDS = [
        'question' => 'Question the facts cannot answer',
        'no_source' => 'Fact with no source left',
        'no_datasheet' => 'Product without a datasheet',
        'test' => 'Test question not answered right',
        'asked' => 'Question a colleague asked in Ask',
    ];

    public const STATUSES = [
        'open' => 'Open',
        'dismissed' => 'Not a gap',
        'closed' => 'Closed',
    ];

    public const REASON_MAX = 300;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['found_at' => 'datetime', 'closed_at' => 'datetime', 'dismissed_at' => 'datetime'];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function dismisser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dismissed_by');
    }
}
