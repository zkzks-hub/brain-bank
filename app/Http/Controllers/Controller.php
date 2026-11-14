<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Tenancy\Workspace;

abstract class Controller
{
    /** The company this request works in. Company screens are "not found" outside one (the Super Admin on the platform). */
    protected function company(): Tenant
    {
        $tenant = Workspace::current()?->tenant;
        abort_unless($tenant, 404);

        return $tenant;
    }
}
