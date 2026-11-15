<?php

namespace App\Advisor;

use App\Ai\Router;
use App\Ai\Tasks;
use App\Jobs\RunAdvisorTests;
use App\Models\ActivityEntry;
use App\Models\AdvisorCase;
use App\Models\AdvisorTestResult;
use App\Models\AdvisorTestRun;
use App\Models\AiModel;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Test runs of the advisor (S11 part 3, plan A15; docs/ADVISOR.md "Test set
 * and gates"): every question of the company's set answered once on one
 * model and effort step, in the background, exactly as a visitor's first
 * question would be (Advisor::compose: the same retrieval, prompt, checks
 * and handoff rules), then scored by the gates.
 *
 * Nothing of a run reaches the website or the advisor's own records and
 * limits; its AI calls are in the ledger and count toward the AI caps.
 */
final class TestRuns
{
    /** Seconds a job may take; a question takes at most Advisor::AI_BUDGET. */
    public const JOB_TIMEOUT = 50;

    /** Seconds in which a job starts new questions. */
    public const WINDOW = 20;

    public static int $window = self::WINDOW;

    /** A question cut off part way is tried this many times in all. */
    public const ATTEMPTS = 2;

    /** Runs a company may start a day (each one spends money). */
    public const DAY_MAX = 10;

    /**
     * Start a run of the whole set; the work is queued.
     *
     * @return array{0: ?AdvisorTestRun, 1: ?string} the run, or why it could not start
     */
    public static function start(Tenant $company, User $user, AiModel $model, string $effort): array
    {
        $model->loadMissing('provider');
        $refusal = app(Router::class)->refusal($model, $company, false);
        if ($refusal !== null) {
            return [null, $refusal];
        }
        $lock = Cache::lock('advisor-tests:start:'.$company->id, 10);
        if (! $lock->get()) {
            return [null, 'A run is being started. Wait a moment.'];
        }
        try {
            if (AdvisorTestRun::query()->where('tenant_id', $company->id)->whereIn('status', AdvisorTestRun::BUSY)->exists()) {
                return [null, 'A test run is still going. Wait for it to finish, or stop it.'];
            }
            if (AdvisorTestRun::query()->where('tenant_id', $company->id)->where('created_at', '>=', now()->startOfDay())->count() >= self::DAY_MAX) {
                return [null, 'You started '.self::DAY_MAX.' test runs today, the most for a day. Try again tomorrow.'];
            }
            $cases = TestSet::cases($company->id);
            if ($cases->isEmpty()) {
                return [null, 'The test set has no question yet.'];
            }

            $run = DB::transaction(function () use ($company, $user, $model, $effort, $cases) {
                $run = AdvisorTestRun::query()->create([
                    'tenant_id' => $company->id, 'ai_model_id' => $model->id, 'provider' => mb_substr($model->provider->name, 0, 64),
                    'model' => $model->model, 'label' => mb_substr($model->label, 0, 64), 'effort' => $effort,
                    'prompt_version' => Tasks::get(Gates::TASK)['version'], 'status' => 'queued', 'cases' => $cases->count(), 'started_by' => $user->id,
                ]);
                $now = now();
                foreach ($cases->chunk(100) as $chunk) {
                    AdvisorTestResult::query()->insert($chunk->map(fn (AdvisorCase $case) => [
                        'tenant_id' => $company->id, 'run_id' => $run->id, 'case_id' => $case->id, 'kind' => $case->kind, 'question' => $case->question,
                        'family' => $case->family?->name, 'right_products' => $case->kind === 'buyer' && $case->rightProducts() !== [] ? json_encode($case->rightProducts()) : null,
                        'must_hand_over' => $case->kind === 'hostile' && $case->must_hand_over, 'status' => 'queued', 'created_at' => $now, 'updated_at' => $now,
                    ])->values()->all());
                }

                return $run;
            });
        } finally {
            $lock->release();
        }
        ActivityEntry::record('advisor.test_started', $company, $run, after: ['run' => '#'.$run->id, 'model' => $run->setup(), 'questions' => (string) $run->cases], actor: $user);
        RunAdvisorTests::dispatch($company->id);

        return [$run, null];
    }

    /** A person stops a run: the questions not answered yet are left out, and it never counts. */
    public static function stop(AdvisorTestRun $run, User $user): bool
    {
        $changed = AdvisorTestRun::query()->whereKey($run->id)->whereIn('status', AdvisorTestRun::BUSY)
            ->update(['status' => 'stopped', 'stopped_by' => $user->id, 'done_at' => now(), 'updated_at' => now()]);
        if ($changed === 1) {
            ActivityEntry::record('advisor.test_stopped', Tenant::query()->find($run->tenant_id), $run, after: ['run' => '#'.$run->id], actor: $user);
        }
        $run->refresh();

        return $changed === 1;
    }

    /** Answer questions of the company's running test for WINDOW seconds. True when more is due. */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('advisor-tests:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $run = AdvisorTestRun::query()->where('tenant_id', $tenant)->whereIn('status', AdvisorTestRun::BUSY)->orderBy('id')->first();
                if (! $run) {
                    return false;
                }
                $result = AdvisorTestResult::query()->where('run_id', $run->id)->where('status', 'queued')->orderBy('id')->first();
                if (! $result) {
                    self::finish($run);

                    continue;
                }
                self::step($run, $result);
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return AdvisorTestRun::query()->where('tenant_id', $tenant)->whereIn('status', AdvisorTestRun::BUSY)->exists();
        } finally {
            $lock->release();
        }
    }

    /** Answer one question of a run, as a visitor's first question. */
    public static function step(AdvisorTestRun $run, AdvisorTestResult $result): void
    {
        if ($run->status === 'queued') {
            $run->forceFill(['status' => 'running'])->save();
        }
        $company = Tenant::query()->find($run->tenant_id);
        $model = AiModel::query()->with('provider')->find($run->ai_model_id);
        $refusal = match (true) {
            $company === null => 'The company is gone.',
            $model === null => 'The model was deleted.',
            $model->model !== $run->model => 'The model\'s id was changed while the run was going.',
            default => app(Router::class)->refusal($model, $company, false),
        };
        if ($refusal !== null) {
            self::fail($run, $refusal);

            return;
        }
        if ($result->attempts >= self::ATTEMPTS) {
            self::save($run, $result, ['status' => 'error', 'error' => 'It stopped '.self::ATTEMPTS.' times while it was being answered.', 'done_at' => now()], 0.0, 0);

            return;
        }
        $result->forceFill(['attempts' => $result->attempts + 1])->save();

        $started = hrtime(true);
        try {
            $turn = Advisor::compose($company, $result->question, model: $model, effort: $run->effort);
        } catch (Throwable $e) {
            report($e);
            if ($result->attempts >= self::ATTEMPTS) {
                self::save($run, $result, ['status' => 'error', 'error' => 'Unexpected error while answering.', 'done_at' => now()], 0.0, 0);
            }

            return;
        }
        $ms = (int) ((hrtime(true) - $started) / 1e6);
        self::save($run, $result, [
            'status' => $turn['status'] === 'failed' ? 'error' : 'done', 'outcome' => $turn['status'], 'answer' => $turn['answer'],
            'sources' => $turn['sources'], 'products' => array_map(fn (array $p) => ['site_id' => $p['site_id'], 'title' => $p['title'], 'code' => $p['code']], $turn['products']),
            'removed' => $turn['removed'], 'clarify' => $turn['clarify'], 'missing' => $turn['missing'], 'handoff_reason' => $turn['handoff_reason'],
            'error' => $turn['error'], 'ai_run' => $turn['ai_run'], 'ms' => $ms, 'done_at' => now(),
        ], $turn['cost'], $ms);
        if ($turn['capped']) {
            self::fail($run->refresh(), 'A monthly AI spending cap stopped the run.');
        }
    }

    /** Score the run once every question is done. */
    public static function finish(AdvisorTestRun $run): void
    {
        try {
            $score = Gates::score($run);
        } catch (Throwable $e) {
            report($e);
            self::fail($run, 'The run could not be scored: the public copy cannot be read right now.');

            return;
        }
        $changed = AdvisorTestRun::query()->whereKey($run->id)->whereIn('status', AdvisorTestRun::BUSY)
            ->update(['status' => 'done', 'gates' => json_encode($score), 'passed' => $score['passed'], 'done_at' => now(), 'updated_at' => now()]);
        if ($changed === 1) {
            $run->refresh();
            ActivityEntry::record('advisor.test_finished', Tenant::query()->find($run->tenant_id), $run,
                after: ['run' => '#'.$run->id, 'model' => $run->setup(), 'result' => $run->passed ? 'Passed' : 'Did not pass'], kind: 'system');
        }
    }

    private static function fail(AdvisorTestRun $run, string $why): void
    {
        $changed = AdvisorTestRun::query()->whereKey($run->id)->whereIn('status', AdvisorTestRun::BUSY)
            ->update(['status' => 'failed', 'error' => mb_substr($why, 0, 255), 'done_at' => now(), 'updated_at' => now()]);
        if ($changed === 1) {
            ActivityEntry::record('advisor.test_failed', Tenant::query()->find($run->tenant_id), $run, after: ['run' => '#'.$run->id, 'why' => $why], kind: 'system');
        }
    }

    private static function save(AdvisorTestRun $run, AdvisorTestResult $result, array $fields, float $cost, int $ms): void
    {
        DB::transaction(function () use ($run, $result, $fields, $cost, $ms) {
            $result->forceFill($fields + ['cost' => $cost])->save();
            AdvisorTestRun::query()->whereKey($run->id)->update([
                'answered' => DB::raw('answered + 1'), 'cost' => DB::raw('cost + '.number_format($cost, 6, '.', '')),
                'ms_total' => DB::raw('ms_total + '.$ms), 'ms_max' => DB::raw('greatest(ms_max, '.$ms.')'), 'updated_at' => now(),
            ]);
        });
    }
}
