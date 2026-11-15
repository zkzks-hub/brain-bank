<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Whether a product's facts must be built again, and how the last build went
 * (docs/KNOWLEDGE.md, part 2). One row per product.
 */
class FactCheck extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['checked_at' => 'datetime', 'version' => 'integer', 'statements' => 'integer', 'facts' => 'integer', 'conflicts' => 'integer'];
    }
}
