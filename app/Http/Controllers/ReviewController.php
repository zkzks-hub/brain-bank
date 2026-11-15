<?php

namespace App\Http\Controllers;

use App\Knowledge\Queue;
use App\Knowledge\Review;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The review app (S7, system plan B2 and B4; docs/KNOWLEDGE.md "Review app,
 * part 1"), phone first: the home with what waits (B2), a session one card at
 * a time (B4) and its summary. The decisions are App\Knowledge\Review.
 *
 * Who: the Super Admin inside a company, and the company's active people with
 * R1. The home also opens for people who only add knowledge (R2). Everyone
 * else, and anyone else's session, gets "not found".
 */
class ReviewController extends Controller
{
    public const STEPS = ['correct', 'reject', 'internal', 'forward'];

    public function home(Request $request): View
    {
        [$user, $company] = \App\Http\Controllers\Review\FamilyController::person($request);
        $canReview = Review::canReview($user, $company);

        $weekStart = now()->startOfWeek();
        $week = ReviewSession::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('started_at', '>=', $weekStart)
            ->toBase()->selectRaw('count(*) as sessions, coalesce(sum(seconds), 0) as seconds')->first();
        $decided = Decision::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('created_at', '>=', $weekStart)
            ->whereNull('undone_at')->where('action', '!=', 'skip')->count();

        return view('review.home', [
            'active' => 'review',
            'company' => $company,
            'open' => Review::open($user, $company),
            'suggestions' => Review::suggestions($user, $company),
            'onBehalf' => Review::onBehalf($user, $company),
            'week' => ['sessions' => (int) $week->sessions, 'minutes' => (int) round($week->seconds / 60), 'decided' => $decided],
            'canReview' => $canReview,
            'canAdd' => \App\Knowledge\Adding::canAdd($user, $company),
            'work' => \App\Work\Tasks::canBoard($user, $company) ? [
                'mine' => \App\Work\Tasks::mine($user, $company)->count(),
                'open' => \App\Work\Tasks::board($user->membershipIn($company))->count(),
            ] : null,
            'texts' => \App\Knowledge\FamilySummary::texts($company->id, $user, null, 3),
            'canTest' => $canTest = \App\Knowledge\Testing::canTest($user, $company),
            'seesTests' => \App\Knowledge\Testing::canSee($user, $company),
            'tests' => $canTest ? \App\Knowledge\Testing::questions($company->id, null, $user->id, 3) : collect(),
        ]);
    }

    public function start(Request $request): RedirectResponse
    {
        [$user, $company] = $this->reviewer($request);
        $data = $request->validate([
            'family' => ['nullable', 'integer'],
            'reason' => ['nullable', 'string', 'max:'.Review::BEHALF_MAX],
            'card' => ['nullable', 'integer', 'min:1'],
        ]);
        $family = isset($data['family'])
            ? CatalogFamily::query()->where('tenant_id', $company->id)->find($data['family']) ?? abort(404)
            : null;
        $session = Review::start($user, $company, $family, $data['reason'] ?? null, isset($data['card']) ? (int) $data['card'] : null);

        return redirect()->route('review.session', $session);
    }

    public function show(Request $request, int $session): View|RedirectResponse
    {
        [$user, $company] = $this->reviewer($request);
        $session = $this->session($company, $user, $session);
        $card = Review::current($session, $user, $company);
        $last = $this->last($company, $session, $request->session()->get('review_last'));

        if (! $card) {
            return $this->summary($company, $session, $user, $last);
        }

        $step = in_array($request->query('step'), self::STEPS, true) ? $request->query('step') : null;
        $evidence = Review::evidence($card, $company);
        if ($step === 'correct' && ! $card->isText() && ! $evidence['fact']) {
            $step = null;
        }
        $left = Review::left($session, $user, $company); // with the card on the screen
        $count = $session->decided + $left;

        return view('review.session', [
            'company' => $company,
            'session' => $session,
            'card' => $card,
            'family' => CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($card->catalog_family_id)->value('name'),
            'number' => $session->decided + 1,
            'count' => $count,
            'minutesLeft' => min(Review::minutes($left), max(1, (int) ceil((Review::MAX_SECONDS - $session->seconds) / 60))),
            'step' => $step,
            'last' => $last,
            'task' => $task = \App\Work\Tasks::forCard($card),
            'targets' => $step === 'forward' ? \App\Work\Tasks::targets($task ?? \App\Work\Tasks::newFor($card, $user)->setRelation('card', $card), $user) : null,
            'internalReasons' => Review::INTERNAL_REASONS,
            'given' => (int) $card->assignee_id === $user->id,
            'giver' => (int) $card->assignee_id === $user->id && $card->assigned_by ? User::query()->whereKey($card->assigned_by)->value('name') : null,
            'discussion' => \App\Work\Discussions::linkFor($user, $company, $card),
        ] + $evidence);
    }

    public function decide(Request $request, int $session, int $card): RedirectResponse
    {
        [$user, $company] = $this->reviewer($request);
        $session = $this->session($company, $user, $session);
        $data = $request->validate([
            'action' => ['required', 'string', 'in:'.implode(',', array_keys(Decision::ACTIONS))],
            'value' => ['nullable', 'string', 'max:500'],
            'unit' => ['nullable', 'string', 'max:40'],
            'pick' => ['nullable', 'string', 'max:24'],
            'statement' => ['nullable', 'string', 'max:'.Review::STATEMENT_MAX],
            'why' => ['nullable', 'string', 'max:'.Review::REASON_MAX],
            'reason' => ['nullable', 'string', 'max:24'],
            'to' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:'.Queue::NOTE_MAX],
        ]);
        $result = Review::decide($session, $card, $user, $company, $data['action'], $data);

        return redirect()->route('review.session', $session)->with('status', $result['status'])
            ->with('review_last', $result['review']?->id);
    }

    public function undo(Request $request, int $session, int $review): RedirectResponse
    {
        [$user, $company] = $this->reviewer($request);
        $session = $this->session($company, $user, $session);

        return redirect()->route('review.session', $session)->with('status', Review::undo($session, $review, $user, $company));
    }

    public function end(Request $request, int $session): RedirectResponse
    {
        [$user, $company] = $this->reviewer($request);
        $session = $this->session($company, $user, $session);
        Review::end($session, $company, 'stopped');

        return redirect()->route('review.session', $session);
    }

    private function summary(Tenant $company, ReviewSession $session, User $user, ?Decision $last): View
    {
        $decisions = Decision::query()->where('tenant_id', $company->id)->where('review_session_id', $session->id)->orderByDesc('id')->get();
        $cards = $decisions->isEmpty() ? collect() : Card::query()->where('tenant_id', $company->id)->whereIn('id', $decisions->pluck('card_id'))
            ->with('fact:id,attribute,value,unit,own_value,own_unit')->get(['id', 'kind', 'statement', 'final_statement', 'fact_id', 'question'])->keyBy('id');
        $counted = $decisions->whereNull('undone_at');

        return view('review.summary', [
            'company' => $company,
            'session' => $session,
            'counts' => collect(Decision::ACTIONS)->map(fn ($label, $action) => $counted->where('action', $action)->count()),
            'decisions' => $decisions,
            'cards' => $cards,
            'more' => Review::suggestions($user, $company)['total'],
            'onBehalf' => $session->on_behalf,
            'last' => $last,
        ]);
    }

    /** The decision just made, for the notice with its Undo button. */
    private function last(Tenant $company, ReviewSession $session, mixed $id): ?Decision
    {
        return is_int($id) ? Decision::query()->where('tenant_id', $company->id)->where('review_session_id', $session->id)
            ->whereNull('undone_at')->find($id) : null;
    }

    /** @return array{0: User, 1: Tenant} */
    private function reviewer(Request $request): array
    {
        $company = Workspace::current()?->tenant;
        abort_unless(Review::canReview($request->user(), $company), 404);

        return [$request->user(), $company];
    }

    private function session(Tenant $company, User $user, int $id): ReviewSession
    {
        return ReviewSession::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->findOrFail($id);
    }
}
