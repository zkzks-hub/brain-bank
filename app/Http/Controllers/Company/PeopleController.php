<?php

namespace App\Http\Controllers\Company;

use App\Access\Permissions;
use App\Auth\SignIn;
use App\Auth\TrustedBrowsers;
use App\Http\Controllers\Controller;
use App\Knowledge\Numbers;
use App\Models\ActivityEntry;
use App\Models\Department;
use App\Models\Membership;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * People in the current company (CEO desk People, A2 inside a company;
 * system plan 5 and 6.2): list, department, permission switches, disable and
 * enable. The company's CEOs and the Super Admin. A CEO edits members only:
 * not themselves, not another CEO, not the platform team (they see them).
 * Every change is logged with the fields before and after.
 */
class PeopleController extends Controller
{
    public function index(Request $request): View
    {
        $company = $this->managed($request);
        $department = (string) $request->query('department');
        $status = in_array($request->query('status'), ['active', 'disabled'], true) ? $request->query('status') : null;
        $search = trim(mb_substr((string) $request->query('q'), 0, 100));
        $like = '%'.addcslashes($search, '%_\\').'%';

        $people = Membership::query()
            ->select('memberships.*')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('memberships.tenant_id', $company->id)
            ->when($status, fn ($query) => $query->where('memberships.status', $status))
            ->when($department === 'none', fn ($query) => $query->where('memberships.level', 'member')->whereNull('memberships.department_id'))
            ->when(ctype_digit($department), fn ($query) => $query->where('memberships.department_id', (int) $department))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query->where('users.name', 'like', $like)->orWhere('users.email', 'like', $like)))
            ->with(['user', 'department'])
            ->orderByRaw("memberships.level = 'ceo' desc")->orderBy('users.name')->orderBy('memberships.id')
            ->paginate(50)->withQueryString();
        $people->getCollection()->each->setRelation('tenant', $company);

        $counts = $company->memberships()->toBase()
            ->selectRaw("sum(status = 'active') as active, sum(status <> 'active') as disabled, sum(status = 'active' and level = 'member' and department_id is null) as unplaced")
            ->first();

        return view('people.index', [
            'active' => 'people',
            'company' => $company,
            'people' => $people,
            'departments' => $company->departments()->orderByRaw('retired_at is not null')->orderBy('name')->get(),
            'filters' => ['department' => $department, 'status' => $status, 'q' => $search],
            'counts' => ['active' => (int) $counts->active, 'disabled' => (int) $counts->disabled, 'unplaced' => (int) $counts->unplaced],
        ]);
    }

    public function show(Request $request, int $membership): View
    {
        [$company, $person] = $this->person($request, $membership);
        $viewer = $request->user();

        return view('people.show', [
            'active' => 'people',
            'company' => $company,
            'person' => $person,
            'editable' => $person->editableBy($viewer),
            // The person's numbers here (plan 6.1), in their own time zone.
            'numbers' => Numbers::for($person->user, $company),
            // Points and badges (plan 6.2, 15; docs/REWARDS.md): for the company's CEOs and the Super Admin, like the Points page.
            'points' => \App\Rewards\Points::canManage($viewer, $company) && ! $person->user->is_super_admin ? [
                'totals' => \App\Rewards\Points::totals($person->user, $company),
                'badges' => \App\Rewards\Badges::forPerson($person->user, $company),
            ] : null,
            'departments' => $company->departments()->inUse()->orderBy('name')->get()
                ->filter(fn (Department $department) => $viewer->is_super_admin || ! $department->platform_team)->values(),
            'activity' => ActivityEntry::query()
                ->where('tenant_id', $company->id)
                ->where(fn ($query) => $query->where('user_id', $person->user_id)
                    ->orWhere(fn ($query) => $query->where('subject_type', 'membership')->where('subject_id', $person->id)))
                ->with('user')->orderByDesc('id')->limit(20)->get(),
        ]);
    }

    public function department(Request $request, int $membership): RedirectResponse
    {
        [$company, $person] = $this->editable($request, $membership);
        if ($person->isCeo()) {
            throw ValidationException::withMessages(['department_id' => 'A CEO belongs to no department.']);
        }
        $data = $request->validate([
            'department_id' => ['required', 'integer', Rule::exists('departments', 'id')->where('tenant_id', $company->id)->whereNull('retired_at')],
        ], ['department_id.required' => 'Choose a department.', 'department_id.exists' => 'Choose one of the departments in use.']);
        $department = Department::findOrFail($data['department_id']);
        if ($department->platform_team && ! $request->user()->is_super_admin) {
            throw ValidationException::withMessages(['department_id' => 'Only the Super Admin places people in the platform team.']);
        }
        if ($department->id === $person->department_id) {
            return $this->back($person, 'Nothing changed.');
        }

        $before = ['department' => $person->department?->name, 'permissions' => $person->switches()];
        $person->update(['department_id' => $department->id, 'permissions' => Membership::startingPermissions('member', $department)]);
        $this->log($company, $person, $before, ['department' => $department->name, 'permissions' => $person->switches()]);

        return $this->back($person, "{$person->user->name} is now in {$department->name}, with its starting permissions.");
    }

    public function permissions(Request $request, int $membership): RedirectResponse
    {
        [$company, $person] = $this->editable($request, $membership);
        $data = $request->validate([
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(Permissions::all()))],
        ]);

        $before = $person->switches();
        $after = Permissions::clean($data['permissions'] ?? []);
        if ($after === $before) {
            return $this->back($person, 'Nothing changed.');
        }

        $person->update(['permissions' => $after]);
        $this->log($company, $person, ['permissions' => $before], ['permissions' => $after]);

        return $this->back($person, "Permissions of {$person->user->name} saved.");
    }

    /** Member to CEO and back: the Super Admin only, since only the Super Admin gives CEO access (invitations). */
    public function level(Request $request, int $membership): RedirectResponse
    {
        [$company, $person] = $this->editable($request, $membership);
        abort_unless($request->user()->is_super_admin, 404);
        $data = $request->validate(['level' => ['required', Rule::in(array_keys(Membership::LEVELS))]]);
        if ($data['level'] === $person->level) {
            return $this->back($person, 'Nothing changed.');
        }

        $before = ['level' => $person->level, 'department' => $person->department?->name, 'permissions' => $person->switches()];
        $person->update(['level' => $data['level'], 'department_id' => null, 'permissions' => Membership::startingPermissions($data['level'], null)]);
        $this->log($company, $person, $before, ['level' => $person->level, 'department' => null, 'permissions' => $person->switches()]);

        return $this->back($person, $person->isCeo()
            ? "{$person->user->name} is now a CEO of {$company->name}. They set up two-step verification at their next step."
            : "{$person->user->name} is now a member. Choose their department.");
    }

    /**
     * Ends this person's access to the company; their history stays. When it
     * was their last company, their open sessions end too (system plan 5.7).
     */
    public function disable(Request $request, int $membership): RedirectResponse
    {
        [$company, $person] = $this->editable($request, $membership);
        if (! $person->isActive()) {
            return $this->back($person, 'Nothing changed.');
        }

        $person->update(['status' => 'disabled']);
        $account = $person->user;
        $last = ! $account->is_super_admin && ! $account->memberships()->where('status', 'active')->exists();
        $ended = $last ? SignIn::endSessions($account) : 0;
        if ($last) {
            TrustedBrowsers::forgetAll($account); // or a trusted browser would sign them in again
        }
        ActivityEntry::record('membership.disabled', $company, $person, after: array_filter(['account' => $account->email, 'sessions' => $ended]));

        return $this->back($person, "{$account->name} can no longer work in {$company->name}.");
    }

    public function enable(Request $request, int $membership): RedirectResponse
    {
        [$company, $person] = $this->editable($request, $membership);
        if ($person->isActive()) {
            return $this->back($person, 'Nothing changed.');
        }

        $person->update(['status' => 'active']);
        ActivityEntry::record('membership.enabled', $company, $person, after: ['account' => $person->user->email]);

        return $this->back($person, "{$person->user->name} can work in {$company->name} again.");
    }

    private function managed(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless($request->user()->managesPeopleIn($company), 404);

        return $company;
    }

    /** @return array{0: Tenant, 1: Membership} any person in the company, active or disabled */
    private function person(Request $request, int $id): array
    {
        $company = $this->managed($request);
        $person = $company->memberships()->with(['user', 'department'])->findOrFail($id)->setRelation('tenant', $company);

        return [$company, $person];
    }

    /** @return array{0: Tenant, 1: Membership} */
    private function editable(Request $request, int $id): array
    {
        [$company, $person] = $this->person($request, $id);
        abort_unless($person->editableBy($request->user()), 403);

        return [$company, $person];
    }

    private function log(Tenant $company, Membership $person, array $before, array $after): void
    {
        ActivityEntry::record('membership.updated', $company, $person, $before, ['account' => $person->user->email] + $after);
    }

    private function back(Membership $person, string $status): RedirectResponse
    {
        return redirect()->route('people.show', $person)->with('status', $status);
    }
}
