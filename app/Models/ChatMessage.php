<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One message in the room or in a private conversation (S13;
 * docs/MESSAGES.md). App\Chat\Messages is the only writer. A removed message
 * keeps who wrote it and when, without its text.
 */
class ChatMessage extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
