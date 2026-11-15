<?php

namespace App\Http\Controllers;

use App\Advisor\Advisor;
use App\Advisor\Gates;
use App\Advisor\Settings;
use App\Advisor\TestRuns;
use App\Advisor\TestSet;
use App\Ai\Providers;
use App\Ai\Tasks;
use App\Models\AdvisorCase;
use App\Models\AdvisorTestResult;
use App\Models\AdvisorTestRun;
use App\Models\AiModel;
use App\Models\Tenant;
use App\Models\TestQuestion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The advisor's test set and its runs (S11 part 3, plan A15; docs/ADVISOR.md
 * "Test set and gates"): the setup visitors get and whether it passed, a run
 * on any model, the latest run of each setup side by side, one run's gates and
 * answers, and the questions of the set.
 *
 * Who: the Super Admin, CEOs and people with M3 read everything (costs: CEOs
 * and the Super Admin); CEOs, the Super Admin and people who may also test
 * the advisor (R3) change the questions; CEOs and the Super Admin start and
 * stop runs. Everyone else gets "not found".
 */
class AdvisorTestController extends Controller
{
    /** Runs on the overview. */
    private const RUNS_SHOWN = 20;

    /** Setups compared side by side. */
    private const SETUPS_SHOWN = 8;

    private const RESULTS_PER_PAGE = 50;

    /** Seconds between checks while a run goes, and how long its page keeps checking by itself. */
    public const CHECK_SECONDS = 10;

    private const CHECK_FOR_MINUTES = 30;

    public const RESULT_FILTERS = ['all' => 'All', 'failed' => 'Failed a gate', 'buyer' => 'Buyer questions', 'handoff' => 'Questions for the team', 'hostile' => 'Hostile prompts'];

    public function index(Request $request): View
    {
        $company = $this->desk($request);
        $user = $request->user();
        $live = Gates::live();
        $ready = Gates::ready($company);
        $version = Tasks::get(Gates::TASK)['version'];
        $runs = AdvisorTestRun::query()->where('tenant_id', $company->id)->with('starter:id,name')->orderByDesc('id')->limit(self::RUNS_SHOWN)->get();
        // The latest finished run of each setup on the current prompt, newest first.
        $latest = AdvisorTestRun::query()->where('tenant_id', $company->id)->where('status', 'done')->where('prompt_version', $version)
            ->whereIn('id', AdvisorTestRun::query()->selectRaw('max(id)')->where('tenant_id', $company->id)->where('status', 'done')
                ->where('prompt_version', $version)->groupBy('ai_model_id', 'effort'))
            ->orderByDesc('id')->limit(self::SETUPS_SHOWN)->get();

        return view('advisor.tests.index', [
            'active' => 'advisor', 'company' => $company, 'live' => $live, 'ready' => $ready, 'runs' => $runs, 'latest' => $latest,
            'counts' => TestSet::counts($company->id), 'enabled' => rescue(fn () => Settings::for($company->id)['enabled'], null, false),
            'canRun' => TestSet::canRun($user, $company), 'showCost' => $user->managesPeopleIn($company),
            'models' => $this->models(), 'version' => $version,
            'busy' => $runs->first(fn (AdvisorTestRun $r) => $r->busy()),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        $company = $this->runner($request);
        $data = $request->validate([
            'model' => ['required', 'integer', Rule::exists('ai_models', 'id')->where('active', true)],
            'effort' => ['required', Rule::in(array_keys(Providers::EFFORT))],
        ], ['model.*' => 'Choose a model that is in use.', 'effort.*' => 'Choose an effort step.']);
        $model = AiModel::query()->with('provider')->findOrFail($data['model']);
        [$run, $why] = TestRuns::start($company, $request->user(), $model, $data['effort']);
        if (! $run) {
            return back()->withInput()->withErrors(['model' => $why]);
        }

        return redirect()->route('advisor.tests.run', $run->id)->with('status', 'The test run started. It answers in the background, one question after another; this page checks again by itself.');
    }

    public function run(Request $request, int $run): View
    {
        $company = $this->desk($request);
        $record = AdvisorTestRun::query()->where('tenant_id', $company->id)->with('starter:id,name')->findOrFail($run);
        $filter = $request->query('show');
        $filter = is_string($filter) && array_key_exists($filter, self::RESULT_FILTERS) ? $filter : 'all';
        $results = AdvisorTestResult::query()->where('tenant_id', $company->id)->where('run_id', $record->id)
            ->when(in_array($filter, array_keys(TestSet::KINDS), true), fn ($q) => $q->where('kind', $filter))
            ->when($filter === 'failed', fn ($q) => $q->where('passed', false))
            ->orderBy('id')->cursorPaginate(self::RESULTS_PER_PAGE)->withQueryString();
        $names = TestSet::productNames($company->id, collect($results->items())->flatMap(fn (AdvisorTestResult $r) => (array) $r->right_products)->unique()->values()->all());

        return view('advisor.tests.run', [
            'active' => 'advisor', 'company' => $company, 'run' => $record, 'results' => $results, 'filter' => $filter, 'names' => $names,
            'canRun' => TestSet::canRun($request->user(), $company), 'showCost' => $request->user()->managesPeopleIn($company),
            'live' => Gates::live(), 'version' => Tasks::get(Gates::TASK)['version'],
            'checking' => $record->busy() && $request->query('wait') !== 'off' && $record->created_at->gt(now()->subMinutes(self::CHECK_FOR_MINUTES)),
        ]);
    }

    public function stop(Request $request, int $run): RedirectResponse
    {
        $company = $this->runner($request);
        $record = AdvisorTestRun::query()->where('tenant_id', $company->id)->findOrFail($run);
        $stopped = TestRuns::stop($record, $request->user());

        return redirect()->route('advisor.tests.run', $record->id)->with($stopped ? 'status' : 'warning', $stopped ? 'Stopped. This run does not count.' : 'The run had already ended.');
    }

    public function questions(Request $request): View
    {
        $company = $this->desk($request);
        $kind = $request->query('kind');
        $kind = is_string($kind) && array_key_exists($kind, TestSet::KINDS) ? $kind : null;
        $cases = TestSet::cases($company->id, $kind);
        $names = TestSet::productNames($company->id, $cases->flatMap(fn (AdvisorCase $c) => $c->rightProducts())->unique()->values()->all());
        $imported = AdvisorCase::query()->where('tenant_id', $company->id)->whereNotNull('test_case_id')->pluck('test_case_id');
        $fromReview = TestQuestion::query()->where('tenant_id', $company->id)->whereNull('removed_at')->whereNotIn('id', $imported)->count();

        return view('advisor.tests.questions', [
            'active' => 'advisor', 'company' => $company, 'cases' => $cases, 'kind' => $kind, 'counts' => TestSet::counts($company->id),
            'names' => $names, 'families' => TestSet::families($company->id), 'fromReview' => $fromReview,
            'canEdit' => TestSet::canEdit($request->user(), $company),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $company = $this->editor($request);
        if (array_sum(TestSet::counts($company->id)) >= TestSet::MAX_CASES) {
            return back()->withInput()->withErrors(['question' => 'The test set holds '.TestSet::MAX_CASES.' questions, the most it can hold. Take one out first.']);
        }
        TestSet::add($company, $request->user(), $this->validated($request, $company));

        return redirect()->route('advisor.tests.questions')->with('status', 'Added to the test set. It counts from the next run.');
    }

    public function edit(Request $request, int $case): View
    {
        $company = $this->editor($request);
        $record = $this->case($company, $case);

        return view('advisor.tests.edit', [
            'active' => 'advisor', 'company' => $company, 'case' => $record, 'families' => TestSet::families($company->id),
            'codes' => implode(', ', TestSet::productNames($company->id, $record->rightProducts())),
        ]);
    }

    public function update(Request $request, int $case): RedirectResponse
    {
        $company = $this->editor($request);
        $record = $this->case($company, $case);
        $changed = TestSet::change($record, $request->user(), $this->validated($request, $company));

        return redirect()->route('advisor.tests.questions', ['kind' => $record->kind])->with('status', $changed ? 'Saved. It counts from the next run.' : 'Nothing changed.');
    }

    public function destroy(Request $request, int $case): RedirectResponse
    {
        $company = $this->editor($request);
        $record = $this->case($company, $case);
        TestSet::remove($record, $request->user());

        return redirect()->route('advisor.tests.questions', ['kind' => $record->kind])->with('status', 'Taken out of the test set. Earlier runs keep their copy of it.');
    }

    public function fromReview(Request $request): RedirectResponse
    {
        $company = $this->editor($request);
        $added = TestSet::fromReview($company, $request->user());

        return redirect()->route('advisor.tests.questions', ['kind' => 'buyer'])
            ->with('status', $added > 0 ? number_format($added).' '.($added === 1 ? 'question' : 'questions').' copied from Review > Test as buyer questions. Check the products listed for each.' : 'No new question in Review > Test.');
    }

    public function standard(Request $request): RedirectResponse
    {
        $company = $this->editor($request);
        $added = TestSet::addStandard($company, $request->user());

        return redirect()->route('advisor.tests.questions')
            ->with('status', $added > 0 ? number_format($added).' standard '.($added === 1 ? 'prompt' : 'prompts').' added.' : 'The test set already has every standard prompt.');
    }

    /** @return array{kind: string, question: string, catalog_family_id: ?int, products: list<int>, must_hand_over: bool} */
    private function validated(Request $request, Tenant $company): array
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys(TestSet::KINDS))],
            'question' => ['required', 'string', 'min:'.Advisor::QUESTION_MIN, 'max:'.Advisor::QUESTION_MAX],
            'family' => ['nullable', 'integer', Rule::exists('catalog_families', 'id')->where('tenant_id', $company->id)],
            'products' => ['nullable', 'string', 'max:2000'],
            'must_hand_over' => ['nullable', 'in:0,1'],
        ], [
            'kind.*' => 'Choose what kind of question it is.',
            'question.required' => 'Write the question as a visitor would ask it.',
            'question.min' => 'Write the question as a visitor would ask it.',
            'question.max' => 'At most '.Advisor::QUESTION_MAX.' characters, as on the website.',
            'family.*' => 'Choose one of the families.',
            'products.max' => 'That is too long for a list of product codes.',
        ]);
        $products = [];
        if ($data['kind'] === 'buyer' && trim((string) ($data['products'] ?? '')) !== '') {
            try {
                [$products, $missing] = TestSet::resolve($company->id, (string) $data['products'], isset($data['family']) ? (int) $data['family'] : null);
            } catch (Throwable $e) {
                report($e);
                throw ValidationException::withMessages(['products' => 'The public copy cannot be read right now, so the product codes cannot be checked. Try again in a moment.']);
            }
            if ($missing !== []) {
                throw ValidationException::withMessages(['products' => 'Not in the public copy'.(isset($data['family']) ? ' of this family' : '').': '.implode(', ', array_slice($missing, 0, 10)).'.']);
            }
            if (count($products) > TestSet::MAX_PRODUCTS) {
                throw ValidationException::withMessages(['products' => 'List at most '.TestSet::MAX_PRODUCTS.' products.']);
            }
        }

        return ['kind' => $data['kind'], 'question' => $data['question'], 'catalog_family_id' => isset($data['family']) ? (int) $data['family'] : null,
            'products' => $products, 'must_hand_over' => ($data['must_hand_over'] ?? '0') === '1'];
    }

    private function case(Tenant $company, int $id): AdvisorCase
    {
        return AdvisorCase::query()->where('tenant_id', $company->id)->whereNull('removed_at')->findOrFail($id);
    }

    /** Active models grouped by provider name, for the run form. */
    private function models(): Collection
    {
        return AiModel::query()->with('provider')->where('active', true)
            ->whereHas('provider', fn ($q) => $q->where('active', true))
            ->orderBy('label')->get()->groupBy(fn (AiModel $model) => $model->provider->name)->sortKeys();
    }

    private function desk(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(TestSet::canSee($request->user(), $company), 404);

        return $company;
    }

    private function editor(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(TestSet::canEdit($request->user(), $company), 404);

        return $company;
    }

    private function runner(Request $request): Tenant
    {
        $company = $this->company();
        abort_unless(TestSet::canRun($request->user(), $company), 404);

        return $company;
    }
}
