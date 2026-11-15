<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One request sent to a provider, in the ledger (system plan 8.1 step 6).
 * Append only. Rows of one run share $run; the last row says how it ended.
 */
class AiCall extends Model
{
    public const UPDATED_AT = null;

    /** ok: valid data. invalid: not JSON or not the schema. limit: cut at the output limit.
     *  refused: the provider declined. error: the provider failed. blocked: no route may take the task. */
    public const OUTCOMES = [
        'ok' => 'Valid',
        'invalid' => 'Not valid',
        'limit' => 'Cut off',
        'refused' => 'Refused',
        'error' => 'Provider error',
        'blocked' => 'Blocked',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['cost' => 'decimal:6', 'created_at' => 'datetime', 'personal' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The AI ledger is append only.'));
        static::deleting(fn () => throw new LogicException('The AI ledger is append only.'));
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The Super Admin who pressed a "Try"; null for real work. */
    public function triedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tried_by');
    }

    public function boost(): BelongsTo
    {
        return $this->belongsTo(AiBoost::class, 'ai_boost_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
