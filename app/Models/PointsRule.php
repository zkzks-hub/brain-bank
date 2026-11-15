<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A company's own value for a points rule or limit (docs/REWARDS.md). Only
 * App\Rewards\Points writes it; without a row the default in code applies.
 */
class PointsRule extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'integer'];
    }
}
