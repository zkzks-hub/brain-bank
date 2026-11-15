<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A verified statement behind a fact, with its source's rank (docs/KNOWLEDGE.md, part 2). */
class FactSource extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['agrees' => 'boolean', 'rank' => 'integer'];
    }

    public function statement(): BelongsTo
    {
        return $this->belongsTo(Statement::class);
    }
}
