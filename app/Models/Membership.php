<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Links an account to a tenant with a level, a department and a status. */
#[Fillable(['tenant_id', 'user_id', 'level', 'department', 'status'])]
class Membership extends Model
{
    /** Levels inside a company (system plan 5.1). The Super Admin is a platform account, not a level. */
    public const LEVELS = ['ceo' => 'CEO', 'member' => 'Member'];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
