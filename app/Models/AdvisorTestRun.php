<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The advisor's test set answered once on one model and effort step, and its
 * gate results (S11 part 3, plan A15 and 8.6; docs/ADVISOR.md).
 */
class AdvisorTestRun extends Model
{
    public const STATUSES = [
        'queued' => 'Waiting to start',
        'running' => 'Running',
        'done' => 'Finished',
        'failed' => 'Stopped',
        'stopped' => 'Stopped by a person',
    ];

    /** Still answering: the screen checks again. */
    public const BUSY = ['queued', 'running'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['gates' => 'array', 'passed' => 'boolean', 'cost' => 'float', 'cases' => 'integer', 'answered' => 'integer',
            'ms_total' => 'integer', 'ms_max' => 'integer', 'done_at' => 'datetime'];
    }

    public function busy(): bool
    {
        return in_array($this->status, self::BUSY, true);
    }

    public function results(): HasMany
    {
        return $this->hasMany(AdvisorTestResult::class, 'run_id');
    }

    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** "DeepSeek · DeepSeek One · Light" */
    public function setup(): string
    {
        return $this->provider.' · '.$this->label.' · '.(\App\Ai\Providers::EFFORT[$this->effort] ?? ucfirst($this->effort));
    }

    /** Average seconds a question took, or null before any. */
    public function seconds(): ?float
    {
        return $this->answered > 0 ? round($this->ms_total / $this->answered / 1000, 1) : null;
    }
}
