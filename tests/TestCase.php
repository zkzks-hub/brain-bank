<?php

namespace Tests;

use App\Models\Department;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PublicHost;
use App\Support\Release;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** Tests that refresh the database roll back both databases: the public copy too (docs/PUBLISHING.md). */
    protected array $connectionsToTransact = ['core', 'public'];

    /**
     * migrate:fresh empties the core database only; the public database is
     * emptied with it, so its migration can create its tables again.
     */
    protected function setUpTraits()
    {
        if (isset(class_uses_recursive(static::class)[\Illuminate\Foundation\Testing\RefreshDatabase::class])
            && ! \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated) {
            $this->app->make(\Illuminate\Contracts\Console\Kernel::class)->call('db:wipe', ['--database' => 'public', '--force' => true]);
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // No test looks up a real address: every host is public unless a test says otherwise.
        PublicHost::$resolver = fn (string $host) => ['93.184.216.34'];
        // No deploy just landed unless a test says so (the checkout's .git/HEAD may be seconds old).
        Release::$markers = [];
    }

    protected function tearDown(): void
    {
        PublicHost::$resolver = null;
        Release::$markers = null;
        // A "Try" button sets a time limit for its page request (App\Ai\TryGuard). In one test
        // process that limit would count on through every later test and end the run part way.
        set_time_limit(0);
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

    /** A signed policy table for $company (docs/PUBLISHING.md): the starting rules, or $rules over them. */
    protected function signedPolicy(Tenant $company, array $rules = []): \App\Models\PublishPolicy
    {
        \App\Models\PublishPolicy::query()->where('tenant_id', $company->id)->where('status', 'signed')->update(['status' => 'replaced']);

        return \App\Models\PublishPolicy::query()->forceCreate(['tenant_id' => $company->id,
            'version' => (int) \App\Models\PublishPolicy::query()->where('tenant_id', $company->id)->max('version') + 1,
            'status' => 'signed', 'rules' => $rules + \App\Publishing\Policy::DEFAULTS, 'signed_at' => now()]);
    }

    protected function membershipOf(User $user, Tenant $company): Membership
    {
        return Membership::where('tenant_id', $company->id)->where('user_id', $user->id)->sole();
    }
}
