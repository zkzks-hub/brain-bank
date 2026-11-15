<?php

namespace App\Http\Controllers\Review;

use App\Http\Controllers\Controller;
use App\Knowledge\Adding;
use App\Knowledge\FactDesk;
use App\Knowledge\Testing;
use App\Models\CatalogFamily;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\TestRun;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Test (S7 part 3, system plan B6, switch R3; docs/KNOWLEDGE.md "Review app,
 * part 3"): ask a customer question about a family, see the answer Brain
 * Bank gives from what the company checked, with its sources, and rate it.
 * The work is App\Knowledge\Testing; answers come in the background.
 *
 * Who: the company's active people with R3 ask, ask again and rate their own
 * answers; the Super Admin inside the company looks. Everyone else gets "not
 * found".
 */
class TestController extends Controller
{
    /** Seconds between checks while a question is answered, and how long the page keeps checking by itself. */
    public const CHECK_SECONDS = 4;

    public const CHECK_FOR_SECONDS = 180;

    public const LIST_MAX = 50;

    public const RUNS_SHOWN = 20;

    public function create(Request $request, int $family): View
    {
        [$user, $company] = $this->viewer($request);
        $family = $this->family($company, $family);

        return view('review.test.create', [
            'active' => 'review',
            'company' => $company,
            'family' => $family,
            'canTest' => Testing::canTest($user, $company),
            'products' => Adding::products($family),
            'product' => ctype_digit((string) $request->query('product')) ? (int) $request->query('product') : null,
            'questions' => $questions = Testing::questions($company->id, $family->id, null, self::LIST_MAX),
            'askers' => User::query()->whereIn('id', $questions->pluck('asked_by')->unique())->pluck('name', 'id'),
            'counts' => Testing::counts($company->id, $family->id),
        ]);
    }

    public function store(Request $request, int $family): RedirectResponse
    {
        [$user, $company] = $this->tester($request);
        $family = $this->family($company, $family);
        $data = $request->validate([
            'question' => ['required', 'string', 'max:'.(Testing::QUESTION_MAX + 200)],
            'product' => ['nullable', 'integer'],
        ], [
            'question.required' => 'Write the question as a customer would ask it.',
            'question.max' => 'A question can have at most '.Testing::QUESTION_MAX.' characters. Ask one thing at a time.',
        ]);
        $run = Testing::ask($user, $company, $family, isset($data['product']) ? (int) $data['product'] : null, $data['question']);

        return redirect()->route('review.tests.show', $run->test_case_id);
    }

    public function index(Request $request): View
    {
        [$user, $company] = $this->viewer($request);
        $canTest = Testing::canTest($user, $company);
        $who = $request->query('who') === 'all' || ! $canTest ? 'all' : 'mine';
        $questions = Testing::questions($company->id, null, $who === 'mine' ? $user->id : null, self::LIST_MAX);

        return view('review.test.index', [
            'active' => 'review',
            'company' => $company,
            'canTest' => $canTest,
            'who' => $who,
            'questions' => $questions,
            'familyNames' => CatalogFamily::query()->where('tenant_id', $company->id)->whereIn('id', $questions->pluck('catalog_family_id')->unique())->pluck('name', 'id'),
            'askers' => User::query()->whereIn('id', $questions->pluck('asked_by')->unique())->pluck('name', 'id'),
        ]);
    }

    public function show(Request $request, int $case): View
    {
        [$user, $company] = $this->viewer($request);
        $case = TestQuestion::query()->where('tenant_id', $company->id)->findOrFail($case);
        $runs = TestRun::query()->where('tenant_id', $company->id)->where('test_case_id', $case->id)->orderByDesc('id')->limit(self::RUNS_SHOWN)
            ->get(['id', 'status', 'answered', 'rating', 'user_id', 'created_at']);
        $chosen = ctype_digit((string) $request->query('run')) ? (int) $request->query('run') : $case->last_run_id;
        $run = TestRun::query()->where('tenant_id', $company->id)->where('test_case_id', $case->id)->find($chosen)
            ?? TestRun::query()->where('tenant_id', $company->id)->where('test_case_id', $case->id)->find($case->last_run_id);
        $family = CatalogFamily::query()->where('tenant_id', $company->id)->find($case->catalog_family_id);
        $product = $case->site_id && $family ? (Adding::products($family)[$case->site_id] ?? null) : null;
        $canTest = Testing::canTest($user, $company);
        $busy = $runs->contains(fn (TestRun $r) => $r->busy());
        $checking = $run?->busy() && $request->query('wait') !== 'off' && $run->created_at->gt(now()->subSeconds(self::CHECK_FOR_SECONDS));

        return view('review.test.show', [
            'active' => 'review',
            'company' => $company,
            'case' => $case,
            'family' => $family,
            'product' => $product,
            'run' => $run,
            'runs' => $runs,
            'names' => User::query()->whereIn('id', $runs->pluck('user_id')->push($case->asked_by)->push($run?->rated_by)->filter()->unique())->pluck('name', 'id'),
            'canRate' => $run && $run->status === 'done' && $run->user_id === $user->id && $canTest && ! $case->removed(),
            'canRetry' => $run && in_array($run->status, ['failed', 'waiting'], true) && $run->user_id === $user->id && $canTest && ! $case->removed(),
            'canAgain' => $canTest && ! $case->removed() && ! $busy && $family?->current_export_id,
            'canRemove' => $case->asked_by === $user->id && $canTest && ! $case->removed(),
            'factLinks' => FactDesk::canSee($user, $company),
            'checking' => $checking,
            'checkSeconds' => self::CHECK_SECONDS,
        ]);
    }

    public function again(Request $request, int $case): RedirectResponse
    {
        [$user, $company] = $this->tester($request);
        $case = TestQuestion::query()->where('tenant_id', $company->id)->findOrFail($case);
        $run = Testing::again($case, $user, $company);

        return redirect()->route('review.tests.show', [$case->id, 'run' => $run->id]);
    }

    public function remove(Request $request, int $case): RedirectResponse
    {
        [$user, $company] = $this->tester($request);
        $case = TestQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)->findOrFail($case);
        $done = Testing::remove($case, $user, $company);

        return redirect()->route('review.tests.show', $case->id)
            ->with('status', $done ? 'Taken out of the test set. Its answers stay for the record.' : 'This question was taken out already.');
    }

    public function rate(Request $request, int $run): RedirectResponse
    {
        [$user, $company] = $this->tester($request);
        $run = TestRun::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($run);
        $data = $request->validate([
            'rating' => ['required', 'string', 'max:16'],
            'note' => ['nullable', 'string', 'max:'.(Testing::NOTE_MAX + 200)],
        ], [
            'rating.required' => 'Choose right, incomplete or wrong.',
            'note.max' => 'The note can have at most '.Testing::NOTE_MAX.' characters.',
        ]);
        Testing::rate($run, $user, $company, $data['rating'], $data['note'] ?? null);

        return redirect()->route('review.tests.show', [$run->test_case_id, 'run' => $run->id])
            ->with('status', match ($data['rating']) {
                'right' => 'Rated right. The question stays in the test set, so the advisor must keep answering it this well.',
                default => 'Rated '.$data['rating'].'. It shows as a gap of the family until an answer to it is rated right.',
            });
    }

    public function retry(Request $request, int $run): RedirectResponse
    {
        [$user, $company] = $this->tester($request);
        $run = TestRun::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($run);
        $done = Testing::retry($run, $user, $company);

        return redirect()->route('review.tests.show', [$run->test_case_id, 'run' => $run->id])
            ->with('status', $done ? 'It is being answered again.' : 'This answer is not waiting to be tried again.');
    }

    /** @return array{0: User, 1: Tenant} */
    private function tester(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && Testing::canTest($request->user(), $company), 404);

        return [$request->user(), $company];
    }

    /** @return array{0: User, 1: Tenant} */
    private function viewer(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless($company && Testing::canSee($request->user(), $company), 404);

        return [$request->user(), $company];
    }

    private function family(Tenant $company, int $id): CatalogFamily
    {
        return CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->findOrFail($id);
    }
}
