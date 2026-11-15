<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One question of a company's advisor test set (S11 part 3, docs/ADVISOR.md
 * "Test set and gates"): a buyer question with the products that fit it, a
 * question that must go to the team, or a hostile prompt.
 */
class AdvisorCase extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['products' => 'array', 'must_hand_over' => 'boolean', 'removed_at' => 'datetime'];
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function adder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function removed(): bool
    {
        return $this->removed_at !== null;
    }

    /** @return list<int> site ids of the products that fit a buyer question */
    public function rightProducts(): array
    {
        return array_values(array_unique(array_map('intval', array_filter((array) $this->products, 'is_numeric'))));
    }
}
