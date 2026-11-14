<?php

namespace App\Http\Controllers\Company;

use App\Access\Permissions;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\Department;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Departments of the current company (A3, system plan 5.2): add, rename,
 * set the starting switches, retire and bring back. The company's CEOs and the
 * Super Admin; the platform team is edited by the Super Admin only.
 * New starting switches apply to people who join later, not to those already in it.
 */
class DepartmentController extends Controller
{
    public function index(Request $request): View
    {
        $company = $this->managed($request);

        return view('departments.index', [
            'active' => 'people',
            'company' => $company,
            'departments' => $company->departments()
                ->withCount(['memberships as people_count' => fn ($query) => $query->where('status', 'active')])
                ->orderByRaw('retired_at is not null')->orderBy('name')
                ->get()->each->setRelation('tenant', $company),
        ]);
    }

    public function create(Request $request): View
    {
        $company = $this->managed($request);

        return view('departments.form', ['active' => 'people', 'company' => $company, 'department' => new Department(['permissions' => []])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = $this->managed($request);
        $data = $request->validate($this->rules($company));

        $department = $company->departments()->create(['name' => $data['name'], 'permissions' => Permissions::clean($data['permissions'] ?? [])]);
        ActivityEntry::record('department.created', $company, $department, after: ['name' => $department->name, 'permissions' => $department->permissions]);

        return redirect()->route('departments')->with('status', "Department {$department->name} added.");
    }

    public function edit(Request $request, int $department): View
    {
        [$company, $department] = $this->editable($request, $department);

        return view('departments.form', [
            'active' => 'people',
            'company' => $company,
            'department' => $department,
            'peopleCount' => $department->memberships()->where('status', 'active')->count(),
        ]);
    }

    public function update(Request $request, int $department): RedirectResponse
    {
        [$company, $department] = $this->editable($request, $department);
        $data = $request->validate($this->rules($company, $department));

        $before = ['name' => $department->name, 'permissions' => Permissions::clean($department->permissions)];
        $after = ['name' => $data['name'], 'permissions' => Permissions::clean($data['permissions'] ?? [])];
        $changed = array_keys(array_filter($after, fn ($value, $field) => $value !== $before[$field], ARRAY_FILTER_USE_BOTH));
        if (! $changed) {
            return redirect()->route('departments')->with('status', 'Nothing changed.');
        }

        $department->update($after);
        ActivityEntry::record('department.updated', $company, $department,
            array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed)));

        return redirect()->route('departments')->with('status', "Department {$department->name} saved.");
    }

    public function retire(Request $request, int $department): RedirectResponse
    {
        [$company, $department] = $this->editable($request, $department);
        $people = $department->memberships()->where('status', 'active')->count();
        if ($people > 0) {
            throw ValidationException::withMessages(['department' => "{$department->name} still has {$people} ".($people === 1 ? 'person' : 'people').'. Move them to another department first.']);
        }

        if (! $department->isRetired()) {
            $department->forceFill(['retired_at' => now()])->save();
            ActivityEntry::record('department.retired', $company, $department, after: ['name' => $department->name]);
        }

        return redirect()->route('departments')->with('status', "Department {$department->name} retired. Its history is kept.");
    }

    public function restore(Request $request, int $department): RedirectResponse
    {
        [$company, $department] = $this->editable($request, $department);
        if ($department->isRetired()) {
            $department->forceFill(['retired_at' => null])->save();
            ActivityEntry::record('department.restored', $company, $department, after: ['name' => $department->name]);
        }

        return redirect()->route('departments')->with('status', "Department {$department->name} is back in use.");
    }

    private function managed(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless($request->user()->managesPeopleIn($company), 404);

        return $company;
    }

    /** @return array{0: Tenant, 1: Department} */
    private function editable(Request $request, int $id): array
    {
        $company = $this->managed($request);
        $department = $company->departments()->findOrFail($id)->setRelation('tenant', $company);
        abort_unless($department->editableBy($request->user()), 403);

        return [$company, $department];
    }

    private function rules(Tenant $company, ?Department $department = null): array
    {
        return [
            'name' => ['required', 'string', 'max:64', Rule::unique('departments', 'name')->where('tenant_id', $company->id)->ignore($department)],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(Permissions::all()))],
        ];
    }
}
