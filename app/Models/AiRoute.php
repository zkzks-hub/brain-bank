<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where one task's requests go (system plan 8.5): a main model, a fallback,
 * our effort step and an output limit. Platform level: one row per task.
 */
class AiRoute extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['max_output_tokens' => 'integer'];
    }

    public function mainModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    public function fallbackModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'fallback_model_id');
    }
}
