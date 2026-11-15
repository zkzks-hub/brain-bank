<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person's conversation in Ask (system plan 14.2, B11; docs/ASK.md). Only
 * that person reads it.
 */
class AiChat extends Model
{
    public const TITLE_MAX = 120;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_at' => 'datetime', 'turns' => 'integer'];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AiChatMessage::class, 'ai_chat_id');
    }
}
