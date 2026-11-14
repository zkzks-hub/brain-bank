<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An offline contract entered by hand. The only place access is read from. */
#[Fillable(['tenant_id', 'plan', 'starts_on', 'ends_on', 'status', 'source', 'contract_ref', 'external_ref', 'notes'])]
class Subscription extends Model
{
    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
