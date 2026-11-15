<?php

namespace App\Http\Controllers\Platform;

use App\Ai\Tasks;
use App\Http\Controllers\Controller;
use App\Models\AiCall;
use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The AI ledger (system plan 8.1 step 6): every request sent to a provider,
 * newest first, with tokens, cost, time and outcome. Super Admin only.
 * Totals by task, provider and day come with the usage screen (S3 part 3).
 */
class AiCallController extends Controller
{
    public function index(Request $request): View
    {
        $task = Tasks::exists((string) $request->query('task')) ? $request->query('task') : null;
        $outcome = array_key_exists((string) $request->query('outcome'), AiCall::OUTCOMES) ? $request->query('outcome') : null;
        $company = $request->query('company');
        $company = $company === 'platform' ? 'platform' : (ctype_digit((string) $company) ? (int) $company : null);

        $query = AiCall::query()
            ->when($task, fn ($q) => $q->where('task', $task))
            ->when($outcome, fn ($q) => $q->where('outcome', $outcome))
            ->when($company === 'platform', fn ($q) => $q->whereNull('tenant_id'))
            ->when(is_int($company), fn ($q) => $q->where('tenant_id', $company));

        return view('platform.ai.calls', [
            'active' => 'ai',
            'calls' => (clone $query)->with(['aiModel.provider', 'tenant', 'user', 'triedBy'])->orderByDesc('id')->simplePaginate(50)->withQueryString(),
            'totals' => (clone $query)->selectRaw('count(*) as calls, coalesce(sum(cost), 0) as cost, coalesce(sum(input_tokens), 0) as input_tokens, coalesce(sum(output_tokens), 0) as output_tokens')->first(),
            'companies' => Tenant::query()->orderBy('name')->get(['id', 'name']),
            'filter' => ['task' => $task, 'outcome' => $outcome, 'company' => $company],
        ]);
    }
}
