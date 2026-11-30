<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiConsent;
use App\Models\AiProvider;
use App\Models\Department;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Companies (tenants) on the platform: list, add with a first contract, edit,
 * and the company page with its contracts, people and recent activity.
 * Super Admin only (route middleware).
 */
class CompanyController extends Controller
{
    public function index(): View
    {
        $today = today();
        $companies = Tenant::query()
            ->with('subscriptions')
            ->withCount(['memberships as people_count' => fn ($query) => $query->where('status', 'active')])
            ->orderBy('name')->orderBy('id')
            ->get();

        $standings = $companies->mapWithKeys(fn (Tenant $company) => [$company->id => $company->standing($today)]);
        $states = $standings->map(fn (array $standing) => $standing[0]);

        return view('platform.companies.index', [
            'active' => 'companies',
            'companies' => $companies,
            'standings' => $standings,
            'totals' => [
                'all' => $companies->count(),
                'running' => $states->filter(fn ($state) => in_array($state, ['active', 'ending'], true))->count(),
                'ending' => $states->filter(fn ($state) => $state === 'ending')->count(),
                'paused' => $states->reject(fn ($state) => in_array($state, ['active', 'ending'], true))->count(),
            ],
        ]);
    }

    public function create(): View
    {
        return view('platform.companies.create', ['active' => 'companies', 'plans' => ContractController::planSuggestions()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->merge(['slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name')))]);
        $data = $request->validate($this->companyRules() + ContractController::rules(withStatus: false));

        $company = DB::transaction(function () use ($data) {
            $company = Tenant::create(['name' => $data['name'], 'slug' => $data['slug']]);
            ActivityEntry::record('company.created', $company, $company, after: ['name' => $company->name, 'slug' => $company->slug]);
            Department::createDefaults($company);

            $contract = $company->subscriptions()->create(ContractController::fields($data) + ['status' => 'active', 'source' => 'offline']);
            ActivityEntry::record('contract.created', $company, $contract, after: ContractController::summary($contract));
            ContractController::recordMargin($company, $contract, null);

            return $company;
        });

        return redirect()->route('platform.companies.show', $company)->with('status', 'Company added with its first contract.');
    }

    public function show(Tenant $company): View
    {
        $company->load(['subscriptions' => fn ($query) => $query->orderByDesc('starts_on')->orderByDesc('id')]);
        $today = today();

        return view('platform.companies.show', [
            'active' => 'companies',
            'company' => $company,
            'today' => $today,
            'standing' => $company->standing($today),
            'people' => $company->memberships()->with(['user', 'department'])->orderBy('status')->orderBy('id')->limit(50)->get(),
            'peopleCount' => $company->memberships()->count(),
            'invitations' => $company->invitations()->open()->orderBy('expires_at')->limit(50)->get(),
            'activity' => ActivityEntry::query()->where('tenant_id', $company->id)->with('user')->orderByDesc('id')->limit(20)->get(),
            'trustDays' => \App\Auth\TrustedBrowsers::platformDays(),
            'aiProviders' => AiProvider::query()->where('active', true)->orderBy('name')->get(),
            'aiConsents' => AiConsent::query()->where('tenant_id', $company->id)->pluck('ai_provider_id')->map(fn ($id) => (int) $id)->all(),
            'connector' => \App\Models\SiteConnector::query()->where('tenant_id', $company->id)->first(),
            'lastExport' => \App\Models\CatalogExport::query()->where('tenant_id', $company->id)->orderByDesc('id')->first(),
            'families' => \App\Models\CatalogFamily::query()->where('tenant_id', $company->id)
                ->selectRaw('count(*) as total, sum(case when check_status = ? and checked_export_id = current_export_id then 1 else 0 end) as checked, sum(defects) as defects', ['done'])->first(),
        ]);
    }

    public function edit(Tenant $company): View
    {
        return view('platform.companies.edit', ['active' => 'companies', 'company' => $company]);
    }

    public function update(Request $request, Tenant $company): RedirectResponse
    {
        $request->merge(['slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name')))]);
        $data = $request->validate($this->companyRules($company));

        $company->fill($data);
        [$before, $after] = ActivityEntry::changes($company);
        if ($after) {
            $company->save();
            ActivityEntry::record('company.updated', $company, $company, $before, $after);
        }

        return redirect()->route('platform.companies.show', $company)->with('status', $after ? 'Company saved.' : 'Nothing changed.');
    }

    private function companyRules(?Tenant $company = null): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('tenants', 'slug')->ignore($company)],
        ];
    }
}
