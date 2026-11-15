<?php

namespace App\Http\Controllers\Platform;

use App\Advisor\Gates;
use App\Ai\Caps;
use App\Ai\Providers;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Ai\TryGuard;
use App\Http\Controllers\Controller;
use App\Models\ActivityEntry;
use App\Models\AdvisorTestRun;
use App\Models\AiCall;
use App\Models\AiCap;
use App\Models\AiModel;
use App\Models\AiRoute;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Task routing (system plan 8.5): for each task the main model, a fallback,
 * the effort step and an output limit, plus a try on the task's sample input.
 * Super Admin only (route middleware).
 */
class AiTaskController extends Controller
{
    public function index(): View
    {
        $routes = AiRoute::query()->with(['mainModel.provider', 'fallbackModel.provider'])->get()->keyBy('task');
        $last = AiCall::query()->whereIn('id', AiCall::query()->selectRaw('max(id)')->groupBy('task'))->get()->keyBy('task');

        return view('platform.ai.tasks', ['active' => 'ai', 'routes' => $routes, 'last' => $last]);
    }

    public function show(Request $request, string $task): View
    {
        $route = AiRoute::query()->with(['mainModel.provider', 'fallbackModel.provider'])->firstOrNew(['task' => $task]);
        $tried = $request->session()->get('ai_try');
        $tryCalls = $tried && ($tried['task'] ?? null) === $task
            ? AiCall::query()->with('aiModel.provider')->where('run', $tried['run'])->orderBy('attempt')->get() : collect();

        $cap = AiCap::query()->where('scope', 'task')->where('ref', $task)->first();
        $spent = (float) DB::table('ai_spend')->where(['month' => Caps::month(), 'scope' => 'task', 'ref' => $task])->value('cost');

        return view('platform.ai.task', [
            'active' => 'ai',
            'cap' => $cap ? Caps::measure($spent, (float) $cap->monthly_usd) : ['spent' => $spent, 'limit' => null, 'state' => 'none'],
            'task' => Tasks::get($task),
            'route' => $route,
            'models' => $this->models(),
            'sampleInput' => Tasks::sample($task),
            'tried' => $tried && ($tried['task'] ?? null) === $task ? $tried : null,
            'tryCalls' => $tryCalls,
            'calls' => AiCall::query()->with(['aiModel.provider', 'tenant', 'user', 'triedBy'])->where('task', $task)->orderByDesc('id')->limit(10)->get(),
            'testRuns' => $task === Gates::TASK ? $this->testRuns() : null,
        ]);
    }

    public function update(Request $request, string $task): RedirectResponse
    {
        $definition = Tasks::get($task);
        $data = $request->validate([
            'ai_model_id' => ['nullable', 'integer', Rule::exists('ai_models', 'id')->where('active', true)],
            'fallback_model_id' => ['nullable', 'integer', Rule::exists('ai_models', 'id')->where('active', true), 'different:ai_model_id'],
            'effort' => ['required', Rule::in(array_keys(Providers::EFFORT))],
            'max_output_tokens' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ], [
            'fallback_model_id.different' => 'The fallback must be a different model.',
            'ai_model_id.exists' => 'Choose a model that is in use.',
            'fallback_model_id.exists' => 'Choose a model that is in use.',
        ]);
        if ($request->filled('fallback_model_id') && ! $request->filled('ai_model_id')) {
            throw ValidationException::withMessages(['ai_model_id' => 'Choose a main model before a fallback.']);
        }
        // The data rule (plan 8.4): an internal task may only be routed to a provider that may receive internal knowledge.
        if ($definition['data'] === 'internal') {
            foreach (['ai_model_id', 'fallback_model_id'] as $field) {
                $model = isset($data[$field]) ? AiModel::with('provider')->find($data[$field]) : null;
                if ($model && ! $model->provider->internal_knowledge) {
                    throw ValidationException::withMessages([$field => "{$model->provider->name} may not receive internal knowledge, and this task works on internal knowledge."]);
                }
            }
        }

        $route = AiRoute::query()->firstOrNew(['task' => $task]);
        $route->fill([
            'ai_model_id' => $data['ai_model_id'] ?? null,
            'fallback_model_id' => $data['fallback_model_id'] ?? null,
            'effort' => $data['effort'],
            'max_output_tokens' => $data['max_output_tokens'] ?? null,
        ]);
        $created = ! $route->exists;
        $gate = $task === Gates::TASK ? $this->switchGate($request, $route) : [];
        [$before, $after] = $this->changes($route);
        if ($created || $after) {
            $route->save();
            ActivityEntry::record('ai.route_updated', subject: $route, before: $created ? [] : $before, after: ['task' => $definition['label']] + $after + $gate);
        }

        return redirect()->route('platform.ai.tasks.show', $task)->with('status', $created || $after ? 'Routing saved.' : 'Nothing changed.');
    }

    /**
     * Runs the task on its sample input, on one model, through the whole contract.
     * Spends tokens. One try per task at a time, within config('ai.try_budget') seconds (M9).
     */
    public function try(Request $request, TaskRunner $runner, string $task): RedirectResponse
    {
        $data = $request->validate(['model' => ['required', 'integer', Rule::exists('ai_models', 'id')->where('active', true)]]);
        $model = AiModel::with('provider')->findOrFail($data['model']);

        $run = TryGuard::run('task:'.$task, fn (int $seconds) => $runner->run($task, Tasks::sample($task), tenant: null, model: $model,
            budget: $seconds, user: $request->user(), triedBy: $request->user()));
        if ($run === null) {
            return redirect()->route('platform.ai.tasks.show', $task)->with('warning', TryGuard::BUSY);
        }

        return redirect()->route('platform.ai.tasks.show', $task)
            ->with('ai_try', ['task' => $task, 'run' => $run->run, 'ok' => $run->ok, 'error' => $run->error, 'data' => $run->data, 'model' => $model->label])
            ->with($run->ok ? 'status' : 'warning', $run->ok ? "{$model->label} returned valid data." : "{$model->label} did not return valid data.");
    }

    /**
     * The switch gate of the website advisor (plan 8.6, docs/ADVISOR.md): a
     * new main model, fallback or effort is saved only when every company
     * whose advisor is on has a passing test run on it, unless the Super
     * Admin gives a reason. Returns what the log entry adds.
     *
     * @throws ValidationException
     */
    private function switchGate(Request $request, AiRoute $route): array
    {
        $changed = ! $route->exists || $route->isDirty(['ai_model_id', 'fallback_model_id', 'effort']);
        if (! $changed || $route->ai_model_id === null) {
            return [];
        }
        $main = AiModel::query()->with('provider')->find($route->ai_model_id);
        $fallback = $route->fallback_model_id ? AiModel::query()->with('provider')->find($route->fallback_model_id) : null;
        try {
            $check = Gates::forRoute($main, $fallback, Gates::effort($route->effort));
        } catch (\Throwable $e) {
            report($e);
            $check = ['problems' => ['The public database cannot be reached, so it is not known which companies have the advisor on.'], 'runs' => []];
        }
        if ($check['problems'] === []) {
            return ['test runs' => $check['runs'] === [] ? 'No company has the advisor on' : implode('; ', $check['runs'])];
        }
        $reason = trim((string) $request->input('override_reason', ''));
        if (mb_strlen($reason) < Gates::OVERRIDE_MIN) {
            throw ValidationException::withMessages(['ai_model_id' => 'This change needs a passing test run for every company whose advisor is on. '.implode(' ', $check['problems'])]
                + ($reason !== '' ? ['override_reason' => 'Give a reason of at least '.Gates::OVERRIDE_MIN.' characters.'] : []));
        }

        return ['without a passing run' => implode(' ', $check['problems']), 'override' => $reason] + ($check['runs'] !== [] ? ['test runs' => implode('; ', $check['runs'])] : []);
    }

    /** The website advisor: the latest finished test run of each company, model and effort on the current prompt (the gates side by side). */
    private function testRuns(): Collection
    {
        $version = Tasks::get(Gates::TASK)['version'];

        return AdvisorTestRun::query()->with('tenant:id,name')->where('status', 'done')->where('prompt_version', $version)
            ->whereIn('id', AdvisorTestRun::query()->selectRaw('max(id)')->where('status', 'done')->where('prompt_version', $version)
                ->groupBy('tenant_id', 'ai_model_id', 'effort'))
            ->orderByDesc('id')->limit(30)->get();
    }

    /** Active models grouped by provider name, for the selects. */
    private function models(): Collection
    {
        return AiModel::query()->with('provider')->where('active', true)
            ->whereHas('provider', fn ($q) => $q->where('active', true))
            ->orderBy('label')->get()->groupBy(fn (AiModel $model) => $model->provider->name)->sortKeys();
    }

    /** The route's changes for the log, with model labels instead of ids. */
    private function changes(AiRoute $route): array
    {
        [$before, $after] = ActivityEntry::changes($route);
        unset($before['task'], $after['task']);
        foreach (['ai_model_id' => 'main', 'fallback_model_id' => 'fallback'] as $field => $name) {
            if (array_key_exists($field, $after)) {
                $label = function ($id) {
                    $model = $id ? AiModel::with('provider')->find($id) : null;

                    return $model ? $model->provider->name.' · '.$model->label : 'None';
                };
                $before[$name] = $label($before[$field]);
                $after[$name] = $label($after[$field]);
                unset($before[$field], $after[$field]);
            }
        }

        return [$before, $after];
    }
}
