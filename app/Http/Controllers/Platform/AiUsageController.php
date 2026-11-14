<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AiCall;
use App\Models\AiProvider;
use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Usage and cost (system plan 8.5): one month of the ledger by day, task,
 * provider and company, optionally for one company. Read straight from
 * ai_calls, so it always matches the calls list. Super Admin only.
 */
class AiUsageController extends Controller
{
    private const SUMS = 'count(*) as calls, sum(case when outcome = \'ok\' then 1 else 0 end) as ok_calls,
        coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens, coalesce(sum(cost), 0) as cost';

    public function index(Request $request): View
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->query('month'))
            ? CarbonImmutable::createFromFormat('!Y-m', $request->query('month')) : CarbonImmutable::now()->startOfMonth();
        $company = $request->query('company');
        $company = $company === 'platform' ? 'platform' : (ctype_digit((string) $company) ? (int) $company : null);

        $query = fn () => AiCall::query()
            ->where('created_at', '>=', $month)->where('created_at', '<', $month->addMonth())
            ->when($company === 'platform', fn ($q) => $q->whereNull('tenant_id'))
            ->when(is_int($company), fn ($q) => $q->where('tenant_id', $company));

        $days = $query()->selectRaw('date(created_at) as day, '.self::SUMS)->groupByRaw('date(created_at)')->orderBy('day')->get();
        $providers = AiProvider::query()->pluck('name', 'id');
        $companies = Tenant::query()->orderBy('name')->get(['id', 'name']);

        return view('platform.ai.usage', [
            'active' => 'ai',
            'month' => $month,
            'previous' => $month->subMonth(),
            'next' => $month->addMonth()->lessThanOrEqualTo(CarbonImmutable::now()) ? $month->addMonth() : null,
            'filter' => ['company' => $company],
            'companies' => $companies,
            'totals' => $query()->selectRaw(self::SUMS)->first(),
            'days' => $days,
            'maxDay' => (float) $days->max('cost'),
            'byTask' => $query()->selectRaw('task, '.self::SUMS)->groupBy('task')->orderByDesc('cost')->get(),
            'byProvider' => $query()->selectRaw('ai_provider_id, '.self::SUMS)->groupBy('ai_provider_id')->orderByDesc('cost')->get()
                ->each(fn ($row) => $row->name = $row->ai_provider_id ? ($providers[$row->ai_provider_id] ?? 'Removed provider') : 'No provider (blocked)'),
            'byCompany' => $company !== null ? collect() : $query()->selectRaw('tenant_id, '.self::SUMS)->groupBy('tenant_id')->orderByDesc('cost')->get()
                ->each(fn ($row) => $row->name = $row->tenant_id ? ($companies->firstWhere('id', $row->tenant_id)?->name ?? 'Company '.$row->tenant_id) : 'Platform (tries)'),
        ]);
    }
}
