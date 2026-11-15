<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A question a person sent from Ask to the open board (docs/ASK.md). Company
 * work from then on: it stays when the conversation is deleted. While it is
 * not withdrawn and no statement added to answer it is found true, it is a gap
 * of kind "asked" of its family, and so a question task on the board.
 */
class AskedQuestion extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['withdrawn_at' => 'datetime'];
    }

    public function withdrawn(): bool
    {
        return $this->withdrawn_at !== null;
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }
}
