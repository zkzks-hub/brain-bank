<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A fact taken out of the public copy at once, without a batch (App\Publishing\PublicCopy::withdraw). */
class PublishWithdrawal extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['row' => 'array', 'created_at' => 'datetime'];
    }
}
