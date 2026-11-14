<?php

namespace App\Models;

use App\Access\Permissions;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Links an account to a tenant with a level, a department, its permission
 * switches and a status. Permissions belong to the membership, not the account.
 */
#[Fillable(['tenant_id', 'user_id', 'level', 'department_id', 'permissions', 'status'])]
class Membership extends Model
{
    /** Levels inside a company (system plan 5.1). The Super Admin is a platform account, not a level. */
    public const LEVELS = ['ceo' => 'CEO', 'member' => 'Member'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['permissions' => 'array', 'ai_custom' => 'boolean', 'ai_monthly_usd' => 'decimal:2'];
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isCeo(): bool
    {
        return $this->level === 'ceo';
    }

    public function levelLabel(): string
    {
        return self::LEVELS[$this->level] ?? ucfirst((string) $this->level);
    }

    /** @return list<string> */
    public function switches(): array
    {
        return Permissions::clean($this->permissions ?? []);
    }

    public function allows(string $switch): bool
    {
        return $this->isActive() && in_array($switch, $this->permissions ?? [], true);
    }

    /** The switches a new membership starts with: the CEO set, or the department's defaults. */
    public static function startingPermissions(string $level, ?Department $department): array
    {
        return $level === 'ceo' ? Permissions::CEO : Permissions::clean($department?->permissions ?? []);
    }

    /**
     * Who may change this person's department, switches and status:
     * the Super Admin always; a CEO of the company for members outside the
     * platform team, never themselves or another CEO (system plan 5.1, 5.6).
     */
    public function editableBy(User $actor): bool
    {
        if ($actor->is_super_admin) {
            return true;
        }

        return $actor->id !== $this->user_id
            && ! $this->isCeo()
            && ! $this->department?->platform_team
            && $actor->managesPeopleIn($this->tenant);
    }
}
