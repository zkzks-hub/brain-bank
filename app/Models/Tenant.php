<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A client company. Platform table: managed by the Super Admin only. */
#[Fillable(['name', 'slug', 'status'])]
class Tenant extends Model
{
    /** Column defaults, so a new instance reads the same before and after it is saved. */
    protected $attributes = ['trusted_browsers' => true];

    protected function casts(): array
    {
        return ['trusted_browsers' => 'boolean'];
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function departments(): HasMany
    {
        return $this->hasMany(Department::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /** The contract that gives access today, if any. Reads the loaded contracts (a company has few). */
    public function currentSubscription(?CarbonInterface $today = null): ?Subscription
    {
        $today ??= today();

        return $this->subscriptions
            ->filter(fn (Subscription $contract) => $contract->covers($today))
            ->sortByDesc(fn (Subscription $contract) => $contract->starts_on->format('Y-m-d').'-'.str_pad((string) $contract->id, 20, '0', STR_PAD_LEFT))
            ->first();
    }

    /** Members can work only while a contract covers today. */
    public function hasAccess(?CarbonInterface $today = null): bool
    {
        return $this->currentSubscription($today) !== null;
    }

    /**
     * The company's standing for screens, with the contract it comes from:
     * the current contract's state, else "scheduled" for a contract that starts
     * later, else the latest contract's state (expired, suspended, ended), else "none".
     *
     * @return array{0: string, 1: ?Subscription}
     */
    public function standing(?CarbonInterface $today = null): array
    {
        $today ??= today();
        if ($current = $this->currentSubscription($today)) {
            return [$current->state($today), $current];
        }

        $byStart = $this->subscriptions->sortBy(fn (Subscription $contract) => $contract->starts_on->format('Y-m-d'));
        if ($next = $byStart->first(fn (Subscription $contract) => $contract->state($today) === 'scheduled')) {
            return ['scheduled', $next];
        }
        $latest = $byStart->last();

        return $latest ? [$latest->state($today), $latest] : ['none', null];
    }
}
