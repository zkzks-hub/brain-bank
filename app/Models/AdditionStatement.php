<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One statement split from added text, as checked in code (App\Knowledge\Adding::check):
 * kept, or dropped with the reason. Never edited after the check, except the
 * author's keep choice and the card it became.
 */
class AdditionStatement extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['keep' => 'boolean', 'position' => 'integer'];
    }
}
