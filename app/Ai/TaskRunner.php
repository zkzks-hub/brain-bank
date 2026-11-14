<?php

namespace App\Ai;

use App\Models\AiCall;
use App\Models\AiModel;
use App\Models\AiRoute;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * The one contract for AI work (system plan 8.1): a task name and its inputs
 * in, checked data out.
 *
 *   $run = app(TaskRunner::class)->run('extract_statements', ['product' => ..., 'source' => ...], $company);
 *   if ($run->ok) { $run->data ... } else { $run->error ... }
 *
 * In order: the task's versioned prompt and schema; the router's models for
 * it (main, then fallback) under the data rule; the adapter call; our own JSON
 * and schema check with one repair request per model; retries with backoff
 * on errors that can pass, then the fallback; one ledger row per request.
 * Before every request the monthly caps are checked (App\Ai\Caps): a
 * provider's cap moves the run to the fallback, any other cap ends it.
 * A run never throws for a provider's failure: it ends with ok = false.
 */
final class TaskRunner
{
    private string $runId = '';

    private int $attempt = 0;

    /** @var list<AiCall> */
    private array $calls = [];

    private array $context = [];

    /** A cap stopped a request in this run; $stopped: the cap that ends it, in words. */
    private bool $capped = false;

    private ?string $stopped = null;

    public function __construct(private readonly Router $router, private readonly Caps $caps) {}

    /**
     * @param  ?Tenant  $tenant  the company whose work this is; null for platform work on sample input
     * @param  ?AiModel  $model  run on this model only, skipping the routing table (a try)
     * @param  ?string  $effort  our effort step for this run; else the route's, else the task's
     * @param  bool  $internal  the inputs hold internal knowledge although the task is public (internal test questions)
     * @param  ?int  $budget  seconds the whole run may take, retries and fallback included
     */
    public function run(string $task, array $inputs, ?Tenant $tenant, ?AiModel $model = null, ?string $effort = null,
        bool $internal = false, ?int $budget = null, ?User $user = null): TaskRun
    {
        $definition = Tasks::get($task);
        $internal = $internal || $definition['data'] === 'internal';
        $route = $model ? null : AiRoute::query()->where('task', $task)->first();
        $effort = array_key_exists((string) $effort, Providers::EFFORT) ? $effort
            : (array_key_exists((string) $route?->effort, Providers::EFFORT) ? $route->effort : $definition['effort']);
        $limit = $route?->max_output_tokens ?: $definition['max_output_tokens'];

        $schema = Tasks::schema($task);
        $system = Tasks::system($task);
        $prompt = Tasks::prompt($task, $inputs);
        $deadline = hrtime(true) + (int) (($budget ?? config('ai.run_budget', 120)) * 1e9);

        $this->runId = (string) Str::uuid();
        $this->attempt = 0;
        $this->calls = [];
        $this->capped = false;
        $this->stopped = null;
        $this->context = [
            'tenant_id' => $tenant?->id, 'task' => $task, 'prompt_version' => $definition['version'],
            'effort' => $effort, 'user_id' => ($user ?? auth()->user())?->id,
        ];

        [$candidates, $reasons] = $this->router->candidates($task, $tenant, $internal, $model);
        if ($candidates === []) {
            $error = 'No model may take this task. '.implode(' ', $reasons);
            $this->record($model, $model ? 'chosen' : 'main', 'first', null, 'blocked', $error);

            return $this->finish(false, null, $error);
        }

        $errors = $reasons;
        foreach ($candidates as [$routeName, $aiModel]) {
            $request = new AiRequest(
                model: $aiModel->model,
                prompt: $prompt,
                system: $system,
                maxTokens: max(1, min($limit, (int) $aiModel->max_output_tokens)),
                effort: $aiModel->effortFor($effort),
                schema: Schema::forProvider($schema),
            );

            [$result, $step] = $this->send($request, $aiModel, $routeName, 'first', $deadline, $errors);
            if ($this->stopped !== null) {
                break;
            }
            if ($result === null) {
                continue;
            }
            [$data, $problems, $outcome] = $this->check($result, $schema);
            $this->record($aiModel, $routeName, $step, $result, $outcome, $problems ? implode(' ', $problems) : null);
            if ($outcome === 'ok') {
                return $this->finish(true, $data, null);
            }
            $errors[] = $aiModel->label.': '.$this->describe($outcome, $problems);
            if ($outcome !== 'invalid') {
                continue; // refused or cut off: another model, not a repair
            }

            // One repair request on the same model, with what was wrong.
            $repair = new AiRequest(
                model: $request->model,
                prompt: $prompt."\n\n".strtr(Tasks::repair(), [
                    '{{errors}}' => '- '.implode("\n- ", $problems),
                    '{{answer}}' => mb_substr($result->text, 0, 8000),
                ]),
                system: $system,
                maxTokens: $request->maxTokens,
                effort: $request->effort,
                schema: $request->schema,
            );
            [$result, $step] = $this->send($repair, $aiModel, $routeName, 'repair', $deadline, $errors);
            if ($this->stopped !== null) {
                break;
            }
            if ($result === null) {
                continue;
            }
            [$data, $problems, $outcome] = $this->check($result, $schema);
            $this->record($aiModel, $routeName, $step, $result, $outcome, $problems ? implode(' ', $problems) : null);
            if ($outcome === 'ok') {
                return $this->finish(true, $data, null);
            }
            $errors[] = $aiModel->label.' after a repair request: '.$this->describe($outcome, $problems);
        }

        return $this->finish(false, null, $this->stopped ?? 'The task failed. '.implode(' ', array_slice($errors, -4)));
    }

    /**
     * One request with retries on errors that can pass. Failed tries get their
     * own ledger rows. Returns the answer (null when the model gave none) and
     * the step it came from: $step on the first try, "retry" after that.
     *
     * @param  list<string>  $errors
     * @return array{0: ?AiResult, 1: string}
     */
    private function send(AiRequest $request, AiModel $model, string $route, string $step, int $deadline, array &$errors): array
    {
        $delays = (array) config('ai.backoff', [2, 6]);
        $tries = 1 + max(0, (int) config('ai.retries', 2));
        for ($try = 1; $try <= $tries; $try++) {
            $left = (int) floor(($deadline - hrtime(true)) / 1e9);
            if ($left < 5) {
                $errors[] = 'The time for this run ran out.';

                return [null, $step];
            }
            if ($cap = $this->caps->blocking($this->context['tenant_id'], $model->ai_provider_id, $this->context['task'])) {
                $this->capped = true;
                $this->record($model, $route, $try === 1 ? $step : 'retry', null, 'blocked', $cap['message']);
                $errors[] = $cap['message'];
                if ($cap['scope'] !== 'provider') {
                    $this->stopped = $cap['message'];
                }

                return [null, $step];
            }
            try {
                return [$model->provider->adapter(timeout: $left)->send($request), $try === 1 ? $step : 'retry'];
            } catch (ProviderError $e) {
                $this->record($model, $route, $try === 1 ? $step : 'retry', null, 'error', $e->getMessage());
                if (! $e->retryable || $try === $tries) {
                    $errors[] = $model->label.': '.$e->getMessage();

                    return [null, $step];
                }
                $wait = (int) ($delays[$try - 1] ?? end($delays) ?: 0);
                if ($wait > 0 && ($deadline - hrtime(true)) / 1e9 > $wait + 5) {
                    Sleep::for($wait)->seconds();
                }
            }
        }

        return [null, $step];
    }

    /** @return array{0: ?array, 1: list<string>, 2: string} data, problems, outcome */
    private function check(AiResult $result, array $schema): array
    {
        if ($result->stop === 'refused') {
            return [null, [], 'refused'];
        }
        $data = Schema::decode($result->text);
        $problems = $data === null ? ['The answer is not a JSON object.'] : Schema::errors($data, $schema);
        if ($problems === []) {
            return [$data, [], 'ok'];
        }

        return [null, $problems, $result->stop === 'limit' ? 'limit' : 'invalid'];
    }

    private function describe(string $outcome, array $problems): string
    {
        return match ($outcome) {
            'refused' => 'the provider declined the request.',
            'limit' => 'the answer was cut off at the output limit.',
            default => 'the answer did not match the schema ('.implode(' ', array_slice($problems, 0, 3)).')',
        };
    }

    private function record(?AiModel $model, string $route, string $step, ?AiResult $result, string $outcome, ?string $error): void
    {
        $this->calls[] = DB::transaction(fn () => tap(AiCall::create($this->context + [
            'run' => $this->runId,
            'attempt' => ++$this->attempt,
            'route' => $route,
            'step' => $step,
            'ai_provider_id' => $model?->ai_provider_id,
            'ai_model_id' => $model?->id,
            'model' => $result ? mb_substr($result->model, 0, 128) : $model?->model,
            'input_tokens' => $result?->inputTokens ?? 0,
            'cached_tokens' => $result?->cachedTokens ?? 0,
            'output_tokens' => $result?->outputTokens ?? 0,
            'cost' => $result && $model ? $model->cost($result->inputTokens, $result->cachedTokens, $result->outputTokens) : 0,
            'milliseconds' => $result?->milliseconds ?? 0,
            'stop' => $result?->stop,
            'outcome' => $outcome,
            'error' => $error === null ? null : mb_substr($error, 0, 255),
            'created_at' => now(),
        ]), fn (AiCall $call) => $this->caps->add($call)));
    }

    private function finish(bool $ok, ?array $data, ?string $error): TaskRun
    {
        return new TaskRun($this->runId, $this->context['task'], $ok, $data, $error === null ? null : mb_substr($error, 0, 1000), $this->calls,
            capped: ! $ok && $this->capped);
    }
}
