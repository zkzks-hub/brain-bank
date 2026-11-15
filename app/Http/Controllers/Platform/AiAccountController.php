<?php

namespace App\Http\Controllers\Platform;

use App\Ai\AccountAi;
use App\Ai\Caps;
use App\Ai\Providers;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Ai\TryGuard;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\AiModel;
use App\Models\Department;
use App\Models\Membership;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Model, effort and budget per account (system plan 8.7, A2): department
 * defaults, each person's own settings in a company, what happens when a
 * budget is used, and a try of a person's AI features. Super Admin only (route).
 */
class AiAccountController extends Controller
{
    public function index(Request $request): View
    {
        $companies = Tenant::query()->orderBy('name')->get(['id', 'name']);
        $company = $companies->firstWhere('id', (int) $request->query('company')) ?? $companies->first();

        $departments = $company ? Department::query()->where('tenant_id', $company->id)->with('aiModel.provider')
            ->orderByRaw('retired_at is not null')->orderBy('name')->get() : collect();
        $people = $company ? Membership::query()->where('tenant_id', $company->id)
            ->with(['user', 'aiModel.provider', 'department.aiModel.provider'])
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'memberships.user_id'))->orderBy('id')
            ->paginate(50)->withQueryString() : null;

        $spent = $company ? DB::table('ai_spend')->where('month', Caps::month())->where('scope', 'account')
            ->where('ref', 'like', $company->id.':%')->pluck('cost', 'ref') : collect();
        $boosts = $company ? AiBoost::query()->live()->where('tenant_id', $company->id)->get()->groupBy('membership_id') : collect();
        $requests = $company ? AiBoost::query()->where('tenant_id', $company->id)->where('status', 'requested')->count() : 0;

        return view('platform.ai.accounts', [
            'active' => 'ai',
            'companies' => $companies,
            'company' => $company,
            'departments' => $departments,
            'people' => $people,
            'rows' => $people ? collect($people->items())->map(function (Membership $membership) use ($spent, $boosts) {
                $settings = AccountAi::settings($membership);
                $used = (float) ($spent[AccountAi::ref($membership->tenant_id, $membership->user_id)] ?? 0);

                return ['membership' => $membership, 'settings' => $settings, 'spent' => $used,
                    'budget' => $settings['budget'] === null ? null : Caps::measure($used, $settings['budget']),
                    'boosts' => $boosts[$membership->id] ?? collect()];
            }) : collect(),
            'requests' => $requests,
            'mode' => AccountAi::mode(),
        ]);
    }

    /** What happens when a person's monthly budget is used: pause, or drop to Light effort. */
    public function mode(Request $request): RedirectResponse
    {
        $data = $request->validate(['mode' => ['required', Rule::in(array_keys(AccountAi::MODES))]]);
        $before = AccountAi::mode();
        if ($data['mode'] !== $before) {
            Setting::put(AccountAi::SETTING, $data['mode']);
            ActivityEntry::record('ai.budget_mode_updated', before: ['when_used' => AccountAi::MODES[$before]], after: ['when_used' => AccountAi::MODES[$data['mode']]]);
        }

        return back()->with('status', 'Saved: when a budget is used, '.lcfirst(AccountAi::MODES[$data['mode']]).'.');
    }

    public function show(Request $request, Membership $membership): View
    {
        $membership->load(['tenant', 'user', 'department.aiModel.provider', 'aiModel.provider']);
        $settings = AccountAi::settings($membership);
        $tried = $request->session()->get('ai_account_try');

        return view('platform.ai.account', [
            'active' => 'ai',
            'membership' => $membership,
            'settings' => $settings,
            'budget' => AccountAi::budget($membership, $settings),
            'spent' => AccountAi::spent($membership),
            'mode' => AccountAi::mode(),
            'models' => AccountAi::models($membership->tenant),
            'boosts' => AiBoost::query()->where('membership_id', $membership->id)->with(['aiModel', 'decider', 'requester'])->orderByDesc('id')->limit(20)->get(),
            'tried' => $tried && ($tried['membership'] ?? null) === $membership->id ? $tried : null,
        ]);
    }

    public function update(Request $request, Membership $membership): RedirectResponse
    {
        $membership->load(['tenant', 'user', 'department']);
        $own = $request->input('source') === 'own';
        $data = $own ? $this->validated($request, $membership->tenant) : [];
        $labels = fn () => self::describe($membership, $membership->ai_custom ? 'Own settings' : 'Department defaults');

        $before = $labels();
        $membership->forceFill([
            'ai_custom' => $own,
            'ai_model_id' => $data['ai_model_id'] ?? null,
            'ai_effort' => $data['ai_effort'] ?? null,
            'ai_effort_ceiling' => $data['ai_effort_ceiling'] ?? null,
            'ai_monthly_usd' => $data['ai_monthly_usd'] ?? null,
        ]);
        if (! $membership->isDirty()) {
            return back()->with('status', 'Nothing changed.');
        }
        $membership->save();
        $membership->unsetRelation('aiModel');
        [$before, $after] = self::diff($before, $labels());
        ActivityEntry::record('ai.account_updated', tenant: $membership->tenant, subject: $membership,
            before: $before, after: ['person' => $membership->user->name] + $after);

        return back()->with('status', "AI settings saved for {$membership->user->name}.");
    }

    public function department(Department $department): View
    {
        $department->load(['tenant', 'aiModel.provider']);

        return view('platform.ai.department', [
            'active' => 'ai',
            'department' => $department,
            'models' => AccountAi::models($department->tenant),
            'following' => $department->memberships()->where('ai_custom', false)->count(),
        ]);
    }

    public function updateDepartment(Request $request, Department $department): RedirectResponse
    {
        $department->load('tenant');
        $data = $this->validated($request, $department->tenant);
        $before = self::describe($department);
        $department->forceFill($data);
        if (! $department->isDirty()) {
            return back()->with('status', 'Nothing changed.');
        }
        $department->save();
        $department->unsetRelation('aiModel');
        [$before, $after] = self::diff($before, self::describe($department));
        ActivityEntry::record('ai.department_updated', tenant: $department->tenant, subject: $department,
            before: $before, after: ['department' => $department->name] + $after);

        return redirect()->route('platform.ai.accounts', ['company' => $department->tenant_id])
            ->with('status', "AI defaults saved for {$department->name}.");
    }

    /**
     * Runs the "Answer a question" sample as this person: their model, effort,
     * budget and boosts. It costs what a real request costs and counts toward
     * the company's and the provider's caps, but not toward the person's budget
     * or boost: the calls are marked as the Super Admin's try, and the company
     * log says who pressed it (quality review L9). The sample holds no company data.
     * One try per person at a time, within config('ai.try_budget') seconds (M9).
     */
    public function try(Request $request, TaskRunner $runner, Membership $membership): RedirectResponse
    {
        $membership->load(['tenant', 'user', 'department']);
        $run = TryGuard::run('account:'.$membership->id, fn (int $seconds) => $runner->personal(
            $membership, 'answer', Tasks::sample('answer'), budget: $seconds, triedBy: $request->user()));
        if ($run === null) {
            return back()->with('warning', TryGuard::BUSY);
        }
        $last = $run->last();
        ActivityEntry::record('ai.account_tried', tenant: $membership->tenant, subject: $membership, after: array_filter([
            'person' => $membership->user->name,
            'model' => $last?->aiModel ? $last->aiModel->provider->name.' · '.$last->aiModel->label : null,
            'result' => $run->ok ? 'Valid data' : mb_substr((string) $run->error, 0, 200),
            'cost' => '$'.number_format($run->cost(), 4),
        ], fn ($value) => $value !== null));

        return back()->with('ai_account_try', [
            'membership' => $membership->id, 'ok' => $run->ok, 'error' => $run->error, 'notice' => $run->notice, 'paused' => $run->paused,
            'model' => $last?->aiModel?->label, 'effort' => $last?->effort, 'cost' => $run->cost(), 'requests' => count($run->calls),
        ])->with($run->ok ? 'status' : 'warning', $run->ok ? 'The try returned valid data.' : 'The try did not return valid data.');
    }

    /**
     * @return array{ai_model_id: ?int, ai_effort: ?string, ai_effort_ceiling: ?string, ai_monthly_usd: ?float}
     */
    private function validated(Request $request, Tenant $tenant): array
    {
        $steps = array_keys(Providers::EFFORT);
        $data = $request->validate([
            'ai_model_id' => ['nullable', 'integer', Rule::exists('ai_models', 'id')->where('active', true)],
            'ai_effort' => ['nullable', Rule::in($steps)],
            'ai_effort_ceiling' => ['nullable', Rule::in($steps)],
            'ai_monthly_usd' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ], [
            'ai_model_id.exists' => 'Choose a model that is in use.',
            'ai_monthly_usd.numeric' => 'Type an amount in dollars, like 10 or 12.50.',
            'ai_monthly_usd.min' => 'A budget cannot be below 0.',
            'ai_monthly_usd.max' => 'A budget cannot be above $100,000.',
        ]);
        if (! empty($data['ai_model_id']) && $reason = AccountAi::refusal(AiModel::with('provider')->find($data['ai_model_id']), $tenant)) {
            throw ValidationException::withMessages(['ai_model_id' => $reason]);
        }
        if (! empty($data['ai_effort']) && ! empty($data['ai_effort_ceiling'])
            && AccountAi::rank($data['ai_effort']) > AccountAi::rank($data['ai_effort_ceiling'])) {
            throw ValidationException::withMessages(['ai_effort' => 'The default effort cannot be above the ceiling.']);
        }

        return [
            'ai_model_id' => ($data['ai_model_id'] ?? null) ? (int) $data['ai_model_id'] : null,
            'ai_effort' => $data['ai_effort'] ?? null ?: null,
            'ai_effort_ceiling' => $data['ai_effort_ceiling'] ?? null ?: null,
            'ai_monthly_usd' => isset($data['ai_monthly_usd']) && $data['ai_monthly_usd'] !== '' ? round((float) $data['ai_monthly_usd'], 2) : null,
        ];
    }

    /** The settings of a person or a department in words, for the log. */
    private static function describe(Membership|Department $holder, ?string $source = null): array
    {
        $model = $holder->ai_model_id ? AiModel::with('provider')->find($holder->ai_model_id) : null;

        return array_filter([
            'source' => $source,
            'model' => $model ? $model->provider->name.' · '.$model->label : 'Task routing',
            'effort' => Providers::EFFORT[$holder->ai_effort] ?? 'Task default',
            'ceiling' => Providers::EFFORT[$holder->ai_effort_ceiling] ?? 'None',
            'budget' => $holder->ai_monthly_usd === null ? 'None' : '$'.number_format((float) $holder->ai_monthly_usd, 2),
        ], fn ($value) => $value !== null);
    }

    /** Only the fields that changed. */
    private static function diff(array $before, array $after): array
    {
        $changed = array_keys(array_filter($after, fn ($value, $key) => ($before[$key] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));

        return [array_intersect_key($before, array_flip($changed)), array_intersect_key($after, array_flip($changed))];
    }
}
