<?php

namespace App\Http\Controllers\Company;

use App\Activity\LogFilter;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The current company's activity log (A4 and CEO desk Activity, system plan 7).
 * What a person sees follows their switches:
 * - the Super Admin, CEOs and M2: everything in the company, including what
 *   the Super Admin did there (plan section 2, point 2);
 * - M1: what the people of their own department did;
 * - everyone else: their own entries.
 * CSV export needs M4 and is logged; opening a log beyond your own is logged once per session.
 */
class ActivityController extends Controller
{
    public function index(Request $request): View
    {
        $company = $this->company();
        $viewer = $request->user();
        [$scope, $query] = $this->scoped($viewer, $company);
        $filter = LogFilter::fromRequest($request);
        [$entries, $next] = $filter->page($query);

        if ($scope !== 'own' && ! $request->session()->has($key = "activity.opened.{$company->id}")) {
            $request->session()->put($key, true);
            ActivityEntry::record('activity.opened', $company, after: ['scope' => $scope]);
        }

        return view('activity.index', [
            'active' => 'activity',
            'platform' => false,
            'title' => $scope === 'own' ? 'My activity' : 'Activity',
            'scope' => $scope,
            'company' => $company,
            'filter' => $filter,
            'entries' => $entries,
            'next' => $next,
            'people' => $this->people($viewer, $company, $scope),
            'companies' => collect(),
            'canExport' => $viewer->holds('M4', $company),
            'route' => 'activity',
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $company = $this->company();
        $viewer = $request->user();
        abort_unless($viewer->holds('M4', $company), 404);
        [$scope, $query] = $this->scoped($viewer, $company);
        $filter = LogFilter::fromRequest($request);
        ActivityEntry::record('activity.exported', $company, after: ['scope' => $scope] + $filter->query());

        return $filter->csv($query, 'activity-'.Str::slug($company->slug).'-'.now()->format('Y-m-d').'.csv');
    }

    /** @return array{0: string, 1: Builder} the viewer's scope and the entries it covers */
    private function scoped(User $viewer, Tenant $company): array
    {
        $query = ActivityEntry::query()->where('tenant_id', $company->id);
        $membership = $viewer->membershipIn($company);

        if ($viewer->managesPeopleIn($company) || $viewer->holds('M2', $company)) {
            return ['all', $query];
        }
        if ($membership?->department_id && $membership->allows('M1')) {
            $colleagues = Membership::query()->where('tenant_id', $company->id)->where('department_id', $membership->department_id)->select('user_id');

            return ['department', $query->where(fn ($query) => $query->whereIn('user_id', $colleagues)->orWhere('user_id', $viewer->id))];
        }

        return ['own', $query->where('user_id', $viewer->id)];
    }

    /** People the viewer can filter by. */
    private function people(User $viewer, Tenant $company, string $scope): Collection
    {
        if ($scope === 'own') {
            return collect();
        }

        $people = User::query()
            ->whereIn('id', Membership::query()->where('tenant_id', $company->id)
                ->when($scope === 'department', fn ($query) => $query->where('department_id', $viewer->membershipIn($company)->department_id))
                ->select('user_id'))
            ->when($scope === 'all', fn ($query) => $query->orWhere('is_super_admin', true))
            ->orderBy('name')->limit(500)->get(['id', 'name', 'is_super_admin']);

        return $people;
    }
}
