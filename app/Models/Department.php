<?php

namespace App\Models;

use App\Access\Permissions;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A department inside one company (system plan 5.2). It sets the starting
 * switches of the people who join it and groups the reports. Retired, never
 * deleted. The platform team is edited by the Super Admin only.
 */
#[Fillable(['tenant_id', 'name', 'permissions', 'platform_team'])]
class Department extends Model
{
    protected $attributes = ['platform_team' => false, 'permissions' => '[]'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'platform_team' => 'boolean', 'retired_at' => 'datetime', 'ai_monthly_usd' => 'decimal:2'];
    }

    /** The AI model set here (plan 8.7); null: the task's routing. */
    public function aiModel(): BelongsTo
    {
        return $this->belongsTo(AiModel::class, 'ai_model_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function scopeInUse(Builder $query): void
    {
        $query->whereNull('retired_at');
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /** The CEO manages the company's own departments; the platform team is the Super Admin's. */
    public function editableBy(User $actor): bool
    {
        return $actor->is_super_admin || (! $this->platform_team && $actor->managesPeopleIn($this->tenant));
    }

    /** The starting departments of a new company (system plan 5.5). */
    public static function createDefaults(Tenant $tenant): void
    {
        foreach (Permissions::DEFAULT_DEPARTMENTS as $department) {
            $tenant->departments()->create($department);
        }
    }
}
