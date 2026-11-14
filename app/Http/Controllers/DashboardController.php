<?php

namespace App\Http\Controllers;

use App\Prototype\SampleData;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The signed-in home (A1). Until the knowledge tables exist (S3 onward) the
 * Super Admin sees the prototype with sample numbers on the platform; inside a
 * company (members, or the Super Admin who opened one) the screen is empty.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        if (! $request->user()->is_super_admin || Workspace::current()?->tenant) {
            return view('dashboard', ['active' => 'dashboard', 'sample' => false]);
        }

        return view('dashboard', ['active' => 'dashboard', 'sample' => true, 'workspace' => SampleData::WORKSPACE] + SampleData::dashboard());
    }
}
