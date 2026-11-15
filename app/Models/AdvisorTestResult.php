<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One question of a test run and the advisor's answer to it, exactly as a
 * visitor would have seen it, with its verdict per gate once the run is
 * scored (docs/ADVISOR.md "Test set and gates").
 */
class AdvisorTestResult extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'right_products' => 'array', 'must_hand_over' => 'boolean', 'answer' => 'array', 'sources' => 'array', 'products' => 'array',
            'removed' => 'array', 'verdicts' => 'array', 'passed' => 'boolean', 'cost' => 'float', 'ms' => 'integer', 'attempts' => 'integer', 'done_at' => 'datetime',
        ];
    }

    /** The gates this question failed, by key. */
    public function failed(): array
    {
        return array_keys(array_filter((array) ($this->verdicts['gates'] ?? []), fn ($v) => $v === false));
    }
}
