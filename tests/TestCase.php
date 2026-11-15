<?php

namespace Tests;

use App\Models\Department;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PublicHost;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // No test looks up a real address: every host is public unless a test says otherwise.
        PublicHost::$resolver = fn (string $host) => ['93.184.216.34'];
    }

    protected function tearDown(): void
    {
        PublicHost::$resolver = null;
        parent::tearDown();
    }

    /** A company with its starting departments and a contract that covers today; $contract overrides its fields, null leaves it without one. */
    protected function company(string $name = 'Acme Sensors', ?array $contract = []): Tenant
    {
        $company = Tenant::create(['name' => $name, 'slug' => Str::slug($name).'-'.Tenant::count()]);
        Department::createDefaults($company);
        if ($contract !== null) {
            $company->subscriptions()->create($contract + ['plan' => 'Standard', 'starts_on' => today()->subMonth(), 'ends_on' => today()->addYear()]);
        }

        return $company;
    }

    /**
     * An account with an active membership in $company (a new company with a running contract by default),
     * in the named department with its starting switches, or with $permissions when given.
     */
    protected function member(?Tenant $company = null, array $attributes = [], string $level = 'member', ?string $department = null, ?array $permissions = null): User
    {
        $company ??= $this->company();
        $user = User::factory()->create($attributes);
        $department = $department ? $company->departments()->where('name', $department)->firstOrFail() : null;
        Membership::create(['tenant_id' => $company->id, 'user_id' => $user->id, 'level' => $level, 'department_id' => $department?->id,
            'permissions' => $permissions ?? Membership::startingPermissions($level, $department)]);

        return $user;
    }

    /** A CEO of $company, with two-step verification on (CEOs must use it). */
    protected function ceo(Tenant $company, array $attributes = []): User
    {
        return $this->member($company, $attributes + ['two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()], 'ceo');
    }

    protected function membershipOf(User $user, Tenant $company): Membership
    {
        return Membership::where('tenant_id', $company->id)->where('user_id', $user->id)->sole();
    }
}
