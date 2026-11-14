<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A company's decision that one provider may receive its internal knowledge
 * (system plan 8.4). Recorded by the Super Admin on the client's word. The
 * provider's own switch must be on as well.
 */
class AiConsent extends Model
{
    protected $guarded = ['id'];

    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }
}
