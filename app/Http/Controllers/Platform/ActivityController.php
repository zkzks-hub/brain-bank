<?php

namespace App\Http\Controllers\Platform;

use App\Activity\LogFilter;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The whole activity log across companies, with platform entries (sign-in,
 * security, accounts) that belong to no company. Super Admin only (route).
 */
class ActivityController extends Controller
{
    public function index(Request $request): View
    {
        $filter = LogFilter::fromRequest($request);
        [$entries, $next] = $filter->page(ActivityEntry::query());

        if (! $request->session()->has('activity.opened.platform')) {
            $request->session()->put('activity.opened.platform', true);
            ActivityEntry::record('activity.opened', after: ['scope' => 'platform']);
        }

        return view('activity.index', [
            'active' => 'platform-activity',
            'platform' => true,
            'title' => 'Activity log',
            'scope' => 'platform',
            'company' => null,
            'filter' => $filter,
            'entries' => $entries,
            'next' => $next,
            // People are filtered from links (an account page), not a list of every account.
            'people' => $filter->person ? User::whereKey($filter->person)->get(['id', 'name', 'is_super_admin']) : collect(),
            'companies' => Tenant::query()->orderBy('name')->get(['id', 'name']),
            'canExport' => true,
            'route' => 'platform.activity',
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filter = LogFilter::fromRequest($request);
        ActivityEntry::record('activity.exported', after: ['scope' => 'platform'] + $filter->query());

        return $filter->csv(ActivityEntry::query(), 'activity-platform-'.now()->format('Y-m-d').'.csv');
    }
}
