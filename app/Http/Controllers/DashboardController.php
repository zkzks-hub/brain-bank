<?php

namespace App\Http\Controllers;

use App\Prototype\SampleData;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The signed-in home (A1). Until the knowledge tables exist (S3 onward) the
 * Super Admin sees the prototype with sample numbers, for approval of the look;
 * everyone else sees an empty state.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        if (! $request->user()->is_super_admin) {
            return view('dashboard', ['active' => 'dashboard', 'sample' => false]);
        }

        return view('dashboard', ['active' => 'dashboard', 'sample' => true, 'workspace' => SampleData::WORKSPACE] + SampleData::dashboard());
    }
}
