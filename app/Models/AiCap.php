<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A monthly spending cap in US dollars (system plan 8.5). scope: overall
 * (ref ''), provider (ref = provider id), task (ref = task name) or company
 * (ref = tenant id). Checked by App\Ai\Caps before every request.
 */
class AiCap extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['monthly_usd' => 'decimal:2'];
    }
}
