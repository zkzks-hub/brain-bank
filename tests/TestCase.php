<?php

namespace Tests;

use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    /** A company with a contract that covers today; $contract overrides its fields, null leaves it without one. */
    protected function company(string $name = 'Acme Sensors', ?array $contract = []): Tenant
    {
        $company = Tenant::create(['name' => $name, 'slug' => Str::slug($name).'-'.Tenant::count()]);
        if ($contract !== null) {
            $company->subscriptions()->create($contract + ['plan' => 'Standard', 'starts_on' => today()->subMonth(), 'ends_on' => today()->addYear()]);
        }

        return $company;
    }

    /** An account with an active membership in $company (a new company with a running contract by default). */
    protected function member(?Tenant $company = null, array $attributes = [], string $level = 'member'): User
    {
        $user = User::factory()->create($attributes);
        Membership::create(['tenant_id' => ($company ?? $this->company())->id, 'user_id' => $user->id, 'level' => $level]);

        return $user;
    }
}
