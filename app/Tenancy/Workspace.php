<?php

namespace App\Tenancy;

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The company a request works in (docs/TENANCY.md). Resolved once per request
 * by the ResolveWorkspace middleware and read with Workspace::current().
 *
 * Members work in one of the companies they have an active membership in; the
 * choice is kept in the session. The Super Admin works on the platform and can
 * open any company (written to that company's activity log).
 */
final class Workspace
{
    public const SESSION_KEY = 'workspace.tenant_id';

    /** @param Collection<int, Tenant> $choices companies a member can switch between */
    private function __construct(
        public readonly ?Tenant $tenant,
        public readonly Collection $choices,
        public readonly bool $platform,
    ) {}

    public static function current(): ?self
    {
        return request()->attributes->get(self::class);
    }

    public static function resolve(User $user, mixed $wanted): self
    {
        $wanted = is_numeric($wanted) ? (int) $wanted : null;

        if ($user->is_super_admin) {
            $tenant = $wanted ? Tenant::with('subscriptions')->find($wanted) : null;

            return new self($tenant, collect(), true);
        }

        $choices = Tenant::query()
            ->whereIn('id', $user->memberships()->where('status', 'active')->select('tenant_id'))
            ->with('subscriptions')
            ->orderBy('name')
            ->get();

        $tenant = $choices->firstWhere('id', $wanted)
            ?? $choices->first(fn (Tenant $tenant) => $tenant->hasAccess())
            ?? $choices->first();

        return new self($tenant, $choices, false);
    }

    /** A member without a company that has a running contract cannot use the app. The Super Admin always can. */
    public function blocked(): bool
    {
        return ! $this->platform && ! $this->tenant?->hasAccess();
    }

    /** Other companies this member could switch to. */
    public function others(): Collection
    {
        return $this->choices->reject(fn (Tenant $tenant) => $tenant->is($this->tenant))->values();
    }
}
