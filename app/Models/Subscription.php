<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A contract. Offline today: entered by hand by the Super Admin. The only
 * place access is read from (docs/TENANCY.md): a company has access on a day
 * when one of its contracts is active and its dates cover that day.
 */
#[Fillable(['tenant_id', 'plan', 'starts_on', 'ends_on', 'status', 'source', 'contract_ref', 'margin_percent', 'external_ref', 'notes'])]
class Subscription extends Model
{
    public const STATUSES = ['active', 'suspended', 'ended'];

    /** A contract ending within this many days is shown as "ending soon". */
    public const ENDING_SOON_DAYS = 30;

    protected function casts(): array
    {
        return ['starts_on' => 'date', 'ends_on' => 'date', 'margin_percent' => 'decimal:2'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** Active and its dates cover the day (end date included). */
    public function covers(CarbonInterface $day): bool
    {
        return $this->status === 'active'
            && $this->starts_on->lte($day)
            && ($this->ends_on === null || $this->ends_on->gte($day));
    }

    /**
     * What the contract means today, for screens:
     * active, ending (active, 30 days left or fewer), scheduled (starts later),
     * expired (active but its end date passed), suspended or ended.
     */
    public function state(?CarbonInterface $today = null): string
    {
        $today ??= today();

        return match (true) {
            $this->status !== 'active' => $this->status,
            $this->starts_on->gt($today) => 'scheduled',
            $this->ends_on !== null && $this->ends_on->lt($today) => 'expired',
            $this->ends_on !== null && $this->daysLeft($today) <= self::ENDING_SOON_DAYS => 'ending',
            default => 'active',
        };
    }

    /** Days left including today, when there is an end date. */
    public function daysLeft(?CarbonInterface $today = null): ?int
    {
        return $this->ends_on ? (int) ($today ?? today())->diffInDays($this->ends_on) + 1 : null;
    }

    /** Whether the dates overlap another contract's dates (an empty end date runs forever). */
    public function overlaps(self $other): bool
    {
        return $this->starts_on->lte($other->ends_on ?? $this->starts_on->copy()->addCentury())
            && $other->starts_on->lte($this->ends_on ?? $other->starts_on->copy()->addCentury());
    }
}
