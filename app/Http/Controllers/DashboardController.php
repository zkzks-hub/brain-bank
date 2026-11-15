<?php

namespace App\Http\Controllers;

use App\Desk\Overview;
use App\Knowledge\Review;
use App\Prototype\SampleData;
use App\Tenancy\Workspace;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The signed-in home (A1). The Super Admin sees the prototype with sample
 * numbers on the platform. Inside a company, its CEOs and the Super Admin see
 * the CEO desk's Overview (App\Desk\Overview, system plan 6.2); people who
 * review cards see what waits for them (the review app, S7); for everyone
 * else it is empty for now.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $user = $request->user();
        $company = Workspace::current()?->tenant;
        if (! $user->is_super_admin || $company) {
            // People who review cards see what waits for them (the review app, S7).
            $review = Review::canReview($user, $company)
                ? ['open' => Review::open($user, $company)] + Review::suggestions($user, $company) : null;
            if (Overview::canSee($user, $company)) {
                return view('desk.overview', ['active' => 'dashboard', 'company' => $company, 'review' => $review, 'overview' => Overview::for($company, zone: \App\Knowledge\WeeklyEmails::timezone($user))]);
            }

            return view('dashboard', ['active' => 'dashboard', 'sample' => false, 'review' => $review]);
        }

        return view('dashboard', ['active' => 'dashboard', 'sample' => true, 'workspace' => SampleData::WORKSPACE] + SampleData::dashboard());
    }
}
