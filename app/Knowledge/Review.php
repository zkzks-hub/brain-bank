<?php

namespace App\Knowledge;

use App\Models\ActivityEntry;
use App\Models\AdditionStatement;
use App\Models\Card;
use App\Models\CardFact;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Fact;
use App\Models\FactSource;
use App\Models\Review as Decision;
use App\Models\ReviewSession;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use App\Work\Tasks as WorkTasks;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The review app (S7, system plan B2 and B4; docs/KNOWLEDGE.md "Review app,
 * part 1"): the people who review cards (switch R1) go through the cards
 * waiting for them in short sessions, on a phone.
 *
 * - A session holds at most MAX_CARDS cards or MAX_SECONDS of work, over
 *   everything waiting or one family (architecture doc section 7, "Stop").
 * - The cards are Routing::queue($membership): given to the person, or of
 *   their topics and held by nobody. The Super Admin sees every waiting card
 *   and reviews on the company's behalf (plan 5.6), with a reason given once
 *   per session; so do platform team accounts that hold R1, for their topics.
 * - The card on someone's screen is not shown to a second reviewer for
 *   HOLD_SECONDS, so two people of one topic do not decide the same card.
 * - Decisions: approve, correct, reject ("not true"), internal (true, staff
 *   only), forward (to a person who may review cards, a department or the
 *   open board: App\Work\Tasks, docs/WORK.md), skip (stays waiting). A card
 *   that is a task ends it when decided, with the credit to the decider.
 *   On a fact card the fact is decided through FactDesk, so its history and
 *   the activity log read the same as on the desk.
 * - Every decision can be undone while nothing changed since.
 */
final class Review
{
    public const MAX_CARDS = 20;

    public const MAX_SECONDS = 600;

    /** The estimate shown before a session (the queue uses the same). */
    public const SECONDS_PER_CARD = 45;

    /** An approval quicker than this is marked (architecture doc section 7: catch rubber-stamping). */
    public const FAST_SECONDS = 3;

    /** Time on one card counts up to this; longer means the phone was put down. */
    public const CARD_SECONDS_CAP = 300;

    /** A session nobody touched for this long has ended. */
    public const IDLE_MINUTES = 30;

    /** A card on someone's screen is kept from other reviewers this long. */
    public const HOLD_SECONDS = 300;

    public const REASON_MAX = 500;

    public const STATEMENT_MAX = 600;

    public const BEHALF_MAX = 300;

    /** Why a true statement stays with the staff. */
    public const INTERNAL_REASONS = [
        'commercial' => 'Pricing or commercial terms',
        'customer' => 'Names a customer or a project',
        'competitor' => 'Names or judges a competitor',
        'other' => 'Another reason',
    ];

    /** Who opens the review app in a company: the Super Admin, and its active people with R1. */
    public static function canReview(User $user, ?Tenant $company): bool
    {
        if (! $company) {
            return false;
        }

        return $user->is_super_admin || (bool) $user->membershipIn($company)?->allows('R1');
    }

    /**
     * Who opens the review app at all: reviewers, people who add what they
     * know (R2) and people who test the advisor (R3), without reviewing cards
     * (docs/KNOWLEDGE.md "Review app, parts 2 and 3").
     */
    public static function canOpen(User $user, ?Tenant $company): bool
    {
        return self::canReview($user, $company) || Adding::canAdd($user, $company) || Testing::canTest($user, $company);
    }

    /** Reviews for the company rather than as one of its people (plan 5.6): the Super Admin and the platform team. */
    public static function onBehalf(User $user, Tenant $company): bool
    {
        return $user->is_super_admin || (bool) $user->membershipIn($company)?->department?->platform_team;
    }

    /** The cards waiting for this reviewer, in queue order. */
    public static function waiting(User $user, Tenant $company): Builder
    {
        if ($user->is_super_admin) {
            return Card::query()->where('tenant_id', $company->id)->waiting()->queued();
        }
        $membership = $user->membershipIn($company);

        return $membership ? Routing::queue($membership) : Card::query()->whereRaw('0 = 1');
    }

    /**
     * What to review next: everything waiting for the person, and up to three
     * families, conflicts first, then the most cards.
     *
     * @return array{total: int, minutes: int, families: Collection<int, array{family: CatalogFamily, cards: int, conflicts: int, minutes: int, topics: list<string>}>}
     */
    public static function suggestions(User $user, Tenant $company): array
    {
        $rows = self::waiting($user, $company)->reorder()->toBase()
            ->selectRaw("catalog_family_id, count(*) as n, min(lane) as lane, sum(case when kind = 'conflict' then 1 else 0 end) as conflicts, group_concat(distinct topic order by topic) as topics")
            ->groupBy('catalog_family_id')->get();
        $total = (int) $rows->sum('n');
        $top = $rows->sortBy([['lane', 'asc'], ['n', 'desc'], ['catalog_family_id', 'asc']])->take(3);
        $families = $top->isEmpty() ? collect() : CatalogFamily::query()->where('tenant_id', $company->id)
            ->whereIn('id', $top->pluck('catalog_family_id'))->get(['id', 'tenant_id', 'name'])->keyBy('id');

        return [
            'total' => $total,
            'minutes' => self::minutes($total),
            'families' => $top->filter(fn ($r) => isset($families[$r->catalog_family_id]))->map(fn ($r) => [
                'family' => $families[$r->catalog_family_id], 'cards' => (int) $r->n, 'conflicts' => (int) $r->conflicts,
                'minutes' => self::minutes((int) $r->n), 'topics' => array_values(array_filter(explode(',', (string) $r->topics))),
            ])->values(),
        ];
    }

    /** About how long $cards cards take, in whole minutes. */
    public static function minutes(int $cards): int
    {
        return $cards > 0 ? (int) ceil($cards * self::SECONDS_PER_CARD / 60) : 0;
    }

    /** The person's session that is still going, if any. One left for IDLE_MINUTES ends here. */
    public static function open(User $user, Tenant $company): ?ReviewSession
    {
        $session = ReviewSession::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('status', 'open')->latest('id')->first();
        if ($session && $session->last_at->lt(now()->subMinutes(self::IDLE_MINUTES))) {
            self::end($session, $company, 'idle');

            return null;
        }

        return $session;
    }

    /**
     * Start a session over everything waiting, or one family. An earlier open
     * session of the person ends. On the company's behalf a reason is needed.
     *
     * @throws ValidationException
     */
    public static function start(User $user, Tenant $company, ?CatalogFamily $family, ?string $reason, ?int $firstCard = null): ReviewSession
    {
        $behalf = self::onBehalf($user, $company);
        $reason = trim((string) $reason);
        if ($behalf && $reason === '') {
            self::fail('reason', 'Say why you review for '.$company->name.'. It is kept with every decision of this session.');
        }
        if (mb_strlen($reason) > self::BEHALF_MAX) {
            self::fail('reason', 'The reason can have at most '.self::BEHALF_MAX.' characters.');
        }

        return DB::transaction(function () use ($user, $company, $family, $behalf, $reason, $firstCard) {
            ReviewSession::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('status', 'open')
                ->lockForUpdate()->get()->each(fn (ReviewSession $s) => self::end($s, $company, 'stopped'));
            $now = now();
            $session = ReviewSession::query()->create([
                'tenant_id' => $company->id, 'user_id' => $user->id, 'catalog_family_id' => $family?->id,
                'on_behalf' => $behalf, 'on_behalf_reason' => $behalf ? $reason : null, 'started_at' => $now, 'last_at' => $now,
            ]);
            // A task's card (the open board, a task page): shown first while it still waits for the person.
            if ($firstCard !== null && self::waiting($user, $company)->whereKey($firstCard)
                ->when($family, fn ($q) => $q->where('catalog_family_id', $family->id))->exists()) {
                $session->forceFill(['card_id' => $firstCard, 'shown_at' => $now])->save();
            }
            ActivityEntry::record('review.session_started', $company, $session, after: ['family' => $family?->name ?? 'Everything waiting']
                + ($behalf ? ['on_behalf' => true] : []));

            return $session;
        });
    }

    /** End a session, with why. Logs its length. */
    public static function end(ReviewSession $session, Tenant $company, string $why): void
    {
        if (! $session->isOpen()) {
            return;
        }
        $session->forceFill(['status' => 'ended', 'end_reason' => $why, 'ended_at' => now(), 'card_id' => null, 'shown_at' => null])->save();
        ActivityEntry::record('review.session_ended', $company, $session, after: [
            'cards' => $session->decided, 'minutes' => $session->minutes(), 'ended' => ReviewSession::END_REASONS[$why] ?? $why,
        ]);
    }

    /**
     * The card on the person's screen: the one shown already while it still
     * waits for them, else the next one, which is then held for them. Null,
     * and the session ends, when a limit is reached or nothing is left.
     */
    public static function current(ReviewSession $session, User $user, Tenant $company): ?Card
    {
        if (! $session->isOpen()) {
            return null;
        }
        if ($session->decided >= self::MAX_CARDS || $session->seconds >= self::MAX_SECONDS) {
            self::end($session, $company, $session->decided >= self::MAX_CARDS ? 'cards' : 'time');

            return null;
        }
        if ($session->card_id) {
            $card = self::waiting($user, $company)->whereKey($session->card_id)->first();
            if ($card) {
                return $card;
            }
        }
        $card = self::candidates($session, $user, $company)->first();
        if (! $card) {
            self::end($session, $company, 'empty');

            return null;
        }
        $session->forceFill(['card_id' => $card->id, 'shown_at' => now()])->save();

        return $card;
    }

    /** Cards left for this session: waiting for the person, of its family, not seen in it, not on another reviewer's screen. */
    private static function candidates(ReviewSession $session, User $user, Tenant $company): Builder
    {
        return self::waiting($user, $company)
            ->when($session->catalog_family_id, fn ($q) => $q->where('catalog_family_id', $session->catalog_family_id))
            ->whereNotIn('id', Decision::query()->select('card_id')->where('tenant_id', $company->id)
                ->where('review_session_id', $session->id)->whereNull('undone_at'))
            ->whereNotIn('id', ReviewSession::query()->select('card_id')->where('tenant_id', $company->id)->where('status', 'open')
                ->whereNotNull('card_id')->where('id', '!=', $session->id)->where('shown_at', '>', now()->subSeconds(self::HOLD_SECONDS)));
    }

    /** How many cards the session may still take (for "Card 3 of 12"). */
    public static function left(ReviewSession $session, User $user, Tenant $company): int
    {
        return min(self::MAX_CARDS - $session->decided, (clone self::candidates($session, $user, $company))->reorder()->count());
    }

    /**
     * Decide the card on the screen.
     *
     * @param  array{value?: ?string, unit?: ?string, pick?: ?string, statement?: ?string, reason?: ?string, why?: ?string, note?: ?string, to?: mixed}  $input
     * @return array{status: string, review: ?Decision}
     *
     * @throws ValidationException
     */
    public static function decide(ReviewSession $session, int $cardId, User $user, Tenant $company, string $action, array $input = []): array
    {
        if (! array_key_exists($action, Decision::ACTIONS)) {
            self::fail('action', 'Choose what to do with this card.');
        }

        return DB::transaction(function () use ($session, $cardId, $user, $company, $action, $input) {
            $session = ReviewSession::query()->where('tenant_id', $company->id)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if (! $session->isOpen()) {
                return ['status' => 'This session has ended.', 'review' => null];
            }
            if ((int) $session->card_id !== $cardId) {
                return ['status' => 'That card is no longer on your screen. Here is the next one.', 'review' => null];
            }
            $now = now();
            $card = Card::query()->where('tenant_id', $company->id)->whereKey($cardId)->lockForUpdate()->first();
            if (! $card || ! in_array($card->status, Card::WAITING, true) || ! self::waiting($user, $company)->whereKey($cardId)->exists()) {
                $session->forceFill(['card_id' => null, 'shown_at' => null, 'last_at' => $now])->save();

                return ['status' => 'Someone else decided this card a moment ago, or it went to another person. Here is the next one.', 'review' => null];
            }

            $fact = $card->fact_id ? Fact::query()->where('tenant_id', $company->id)->whereKey($card->fact_id)->lockForUpdate()->first() : null;
            if (! $card->isText() && ! $fact && in_array($action, Decision::SETTLING, true)) {
                self::fail('action', 'The fact of this card is gone, so there is nothing to decide. Skip it: it leaves the queue when the cards are built again.');
            }
            $seconds = (int) min(self::CARD_SECONDS_CAP, $session->shown_at ? abs($now->getTimestamp() - $session->shown_at->getTimestamp()) : 0);
            $cardBefore = self::cardState($card);
            $factBefore = $fact ? FactDesk::snapshot($fact) : null;
            $task = WorkTasks::forCard($card, true);
            $taskBefore = WorkTasks::snapshot($task);
            $behalf = $session->on_behalf ? 'On the company\'s behalf: '.$session->on_behalf_reason : null;
            // "fast": an approval made in under FAST_SECONDS, which earns no points (docs/REWARDS.md).
            $context = ['card' => $card->id, 'session' => $session->id] + ($session->on_behalf ? ['on_behalf' => true] : [])
                + ($action === 'approve' && $seconds < self::FAST_SECONDS ? ['fast' => true] : []);
            $factDecided = false;
            $statement = null;
            $reason = null;
            $forwardTo = null;
            $outcome = null;

            switch ($action) {
                case 'approve':
                    // A fact someone approved or corrected already stays as it is: the reviewer agrees with it.
                    if ($fact && ! in_array($fact->status, Fact::SETTLED, true)) {
                        $message = FactDesk::decide($fact, $user, $company, 'approve', ['reason' => $behalf], $context);
                        $factDecided = true;
                    } else {
                        $message = 'Approved. It carries your name.';
                    }
                    $outcome = 'approved';
                    break;

                case 'correct':
                    $reason = self::reason($input['why'] ?? null, false);
                    if ($fact) {
                        [$value, $unit, $picked] = self::corrected($fact, $input);
                        if ($value === $fact->value && $unit === ($fact->unit === '' ? null : $fact->unit)) {
                            // The reviewer picked what the sources' best value says: that is an approval
                            // (of the sources' value, so a correction made earlier goes).
                            $action = 'approve';
                            $factDecided = ! ($fact->status === 'approved' && ! $fact->isCorrected());
                            $message = $factDecided
                                ? FactDesk::decide($fact, $user, $company, 'approve', ['reason' => self::join($behalf, $reason)], $context)
                                : 'Approved. It carries your name.';
                            $outcome = 'approved';
                            break;
                        }
                        $reason ??= $picked;
                        if ($reason === null) {
                            self::fail('why', 'Say what was wrong, so the next person understands the correction.');
                        }
                        $message = FactDesk::decide($fact, $user, $company, 'correct', ['value' => $value, 'unit' => $unit, 'reason' => self::join($behalf, $reason)], $context);
                        $factDecided = true;
                    } else {
                        $statement = trim((string) ($input['statement'] ?? ''));
                        if ($statement === '') {
                            self::fail('statement', 'Write the answer as it should read.');
                        }
                        if (mb_strlen($statement) > self::STATEMENT_MAX) {
                            self::fail('statement', 'The answer can have at most '.self::STATEMENT_MAX.' characters.');
                        }
                        if ($statement === trim((string) $card->statement)) {
                            self::fail('statement', 'That is the '.($card->kind === 'added' ? 'statement' : 'drafted answer').' as it is. Approve it instead, or change the words.');
                        }
                        $message = $card->kind === 'added' ? 'Corrected. Your words replace the statement, with your name.' : 'Corrected. Your words replace the draft, with your name.';
                    }
                    $outcome = 'corrected';
                    break;

                case 'reject':
                    $reason = self::reason($input['why'] ?? null, true);
                    if ($fact) {
                        $factDecided = $fact->status !== 'rejected';
                        $message = $factDecided
                            ? FactDesk::decide($fact, $user, $company, 'reject', ['reason' => self::join($behalf, $reason)], $context)
                            : 'Marked as not true.';
                    } else {
                        $message = 'Marked as not true. The answer is not used.';
                    }
                    $outcome = 'rejected';
                    break;

                case 'internal':
                    $key = (string) ($input['reason'] ?? '');
                    if (! array_key_exists($key, self::INTERNAL_REASONS)) {
                        self::fail('reason', 'Choose why it stays with the staff.');
                    }
                    $note = trim((string) ($input['why'] ?? ''));
                    if ($key === 'other' && $note === '') {
                        self::fail('why', 'Say why it stays with the staff.');
                    }
                    $reason = self::reason(self::INTERNAL_REASONS[$key].($note !== '' ? ': '.$note : ''), true);
                    if ($fact) {
                        if (! in_array($fact->status, Fact::SETTLED, true)) {
                            FactDesk::decide($fact, $user, $company, 'approve', ['reason' => $behalf], $context);
                        }
                        FactDesk::hold($fact, $user, $company, self::join($behalf, $reason));
                        $factDecided = true;
                    }
                    $message = 'Kept internal: true, and only for the staff. Customers and the public advisor never see it.';
                    $outcome = 'internal';
                    break;

                case 'forward':
                    [$to, $toId] = WorkTasks::parseTarget($input['to'] ?? null);
                    if ($to === 'person' && $toId === $user->id) {
                        self::fail('to', 'Choose someone else: the card is with you already.');
                    }
                    $forwarded = WorkTasks::forwardCard($company, $user, $card, $to, $toId, $input['note'] ?? null, $context);
                    $forwardTo = $forwarded['person'];
                    $reason = $forwarded['task']->note;
                    $message = $forwarded['message'];
                    break;

                default: // skip
                    $message = 'Skipped. It stays in your queue for another session.';
            }

            if ($outcome !== null) {
                $card->refresh();
                $card->forceFill([
                    'status' => 'done', 'reviewed_at' => $now, 'reviewed_by' => $user->id, 'outcome' => $outcome, 'final_statement' => $statement,
                    'note' => $session->on_behalf ? 'Reviewed on the company\'s behalf.' : 'Reviewed in the review app.',
                ])->save();
                if (! $fact) {
                    ActivityEntry::record(($card->kind === 'added' ? 'knowledge.added_' : 'knowledge.card_').$outcome, $company, $card, before: ['status' => $cardBefore['status']],
                        after: ['status' => 'done', 'with_reason' => $reason !== null] + $context);
                }
                $task = WorkTasks::cardDecided($card, $user, $company, $context) ?? $task;
            } elseif ($action === 'forward') {
                $task = $forwarded['task'];
            }
            $taskAfter = $task ? WorkTasks::snapshot($task->refresh()) : null;

            $fact?->refresh();
            $review = Decision::query()->create([
                'tenant_id' => $company->id, 'review_session_id' => $session->id, 'card_id' => $card->id, 'user_id' => $user->id,
                'action' => $action, 'fact_id' => $fact?->id, 'fact_event_id' => $factDecided ? FactDesk::lastEvent($fact) : null,
                'forwarded_to' => $forwardTo,
                'before' => ['card' => $cardBefore, 'fact' => $factBefore] + ($taskAfter ? ['task' => $taskBefore] : []),
                'after' => ['card' => self::cardState($card->refresh()), 'fact' => $fact ? FactDesk::snapshot($fact) : null] + ($taskAfter ? ['task' => $taskAfter] : []),
                'statement' => $statement, 'reason' => $reason, 'reach' => self::reach($card, $user, $company, $session->on_behalf),
                'seconds' => $seconds, 'fast' => $action === 'approve' && $seconds < self::FAST_SECONDS, 'created_at' => $now,
            ]);
            $session->forceFill(['decided' => $session->decided + 1, 'seconds' => $session->seconds + $seconds,
                'card_id' => null, 'shown_at' => null, 'last_at' => $now])->save();
            if ($outcome !== null) {
                self::regap($card);
            }

            return ['status' => $message, 'review' => $review];
        });
    }

    /**
     * Undo a decision of the person's session: the card waits again and its
     * fact is as it was. Refused when the card or the fact changed since.
     */
    public static function undo(ReviewSession $session, int $reviewId, User $user, Tenant $company): string
    {
        return DB::transaction(function () use ($session, $reviewId, $user, $company) {
            $session = ReviewSession::query()->where('tenant_id', $company->id)->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $review = Decision::query()->where('tenant_id', $company->id)->where('review_session_id', $session->id)
                ->where('user_id', $user->id)->whereKey($reviewId)->lockForUpdate()->first();
            if (! $review) {
                return 'There is no such decision in this session.';
            }
            if ($review->undone_at) {
                return 'This decision was undone already.';
            }
            $card = Card::query()->where('tenant_id', $company->id)->whereKey($review->card_id)->lockForUpdate()->first();
            $now = now();
            if ($review->action !== 'skip') {
                if (! $card || self::cardState($card) != $review->after['card']) {
                    return 'This card changed since, so the decision stays. It can be changed on the knowledge desk.';
                }
                $taskAfter = $review->after['task'] ?? null;
                if ($taskAfter !== null && ! WorkTasks::unchanged($company, $taskAfter)) {
                    return 'The task of this card changed since, so the decision stays.';
                }
                if ($review->fact_event_id) {
                    $fact = Fact::query()->where('tenant_id', $company->id)->whereKey($review->fact_id)->first();
                    if (! $fact || FactDesk::restore($fact, $user, $company, $review->before['fact'], (int) $review->fact_event_id) === null) {
                        return 'The fact changed since, so the decision stays. It can be changed on the knowledge desk.';
                    }
                }
                if ($taskAfter !== null) {
                    WorkTasks::undo($company, $review->before['task'] ?? null, $taskAfter);
                }
                $card->forceFill(self::fromState($review->before['card']))->save();
                ActivityEntry::record('knowledge.card_decision_undone', $company, $card, before: ['decision' => $review->label()],
                    after: ['status' => $card->status, 'card' => $card->id, 'session' => $session->id]);
                self::regap($card);
            }
            $review->forceFill(['undone_at' => $now])->save();
            $back = $session->isOpen() && $card && in_array($card->status, Card::WAITING, true);
            $session->forceFill(['decided' => max(0, $session->decided - 1), 'last_at' => $now]
                + ($back ? ['card_id' => $card->id, 'shown_at' => $now] : []))->save();

            return $review->action === 'skip' ? 'Undone: the card is back in this session.' : 'Undone: the card waits for a decision again.';
        });
    }

    /**
     * What a card rests on, for the card on the screen: its fact and what each
     * source says (fact cards), or the facts a drafted answer cites, with
     * their best quote. A fixed number of queries.
     *
     * @return array{fact: ?Fact, product: ?CatalogItem, rows: list<array{fact: Fact, statement: ?Statement, source: ?CatalogSource, agrees: bool, rank: int}>, choices: list<array{key: string, value: string, unit: ?string, label: string}>, products: Collection}
     */
    public static function evidence(Card $card, Tenant $company): array
    {
        $factIds = $card->fact_id ? [(int) $card->fact_id]
            : CardFact::query()->where('tenant_id', $company->id)->where('card_id', $card->id)->orderBy('id')->limit(12)->pluck('fact_id')->map(fn ($id) => (int) $id)->all();
        $facts = $factIds === [] ? collect() : Fact::query()->where('tenant_id', $company->id)->whereIn('id', $factIds)->get()->keyBy('id');
        $links = $facts->isEmpty() ? collect() : FactSource::query()->where('tenant_id', $company->id)->whereIn('fact_id', $facts->keys())
            ->orderByDesc('agrees')->orderByDesc('rank')->orderBy('statement_id')->get()->groupBy('fact_id');
        $statements = $links->isEmpty() ? collect() : Statement::query()->where('tenant_id', $company->id)
            ->whereIn('id', $links->flatten()->pluck('statement_id'))->get(['id', 'attribute', 'value', 'unit', 'quote', 'page', 'catalog_source_id'])->keyBy('id');
        $sources = $statements->isEmpty() ? collect() : CatalogSource::query()->where('tenant_id', $company->id)
            ->whereIn('id', $statements->pluck('catalog_source_id')->unique())->get(['id', 'kind', 'url', 'host'])->keyBy('id');
        $exportId = CatalogFamily::query()->where('tenant_id', $company->id)->whereKey($card->catalog_family_id)->value('current_export_id');
        $siteIds = $facts->pluck('site_id')->push($card->site_id)->filter()->unique()->values();
        $products = $exportId && $siteIds->isNotEmpty() ? CatalogItem::query()->where('tenant_id', $company->id)->where('catalog_export_id', $exportId)
            ->whereIn('site_id', $siteIds)->get(['site_id', 'title', 'sku', 'url'])->keyBy('site_id') : collect();

        $rows = [];
        foreach ($factIds as $id) {
            if (! isset($facts[$id])) {
                continue;
            }
            $factRows = $links[$id] ?? collect();
            // A drafted answer shows the best quote of each fact it cites; a fact card shows every source.
            foreach ($card->kind === 'draft' ? $factRows->where('agrees', true)->take(1) : $factRows as $link) {
                $statement = $statements[$link->statement_id] ?? null;
                $rows[] = ['fact' => $facts[$id], 'statement' => $statement, 'source' => $sources[$link->catalog_source_id] ?? null,
                    'agrees' => (bool) $link->agrees, 'rank' => (int) $link->rank];
            }
        }

        $fact = $card->fact_id ? ($facts[(int) $card->fact_id] ?? null) : null;
        $choices = [];
        if ($fact && $card->kind === 'conflict') {
            foreach ($rows as $row) {
                if (! $row['statement']) {
                    continue;
                }
                $value = (string) $row['statement']->value;
                $unit = $row['statement']->unit === '' ? null : $row['statement']->unit;
                $key = 's'.$row['statement']->id;
                $label = Fact::join($value, $unit);
                if (! collect($choices)->contains(fn ($c) => mb_strtolower($c['label']) === mb_strtolower($label))) {
                    $choices[] = ['key' => $key, 'value' => $value, 'unit' => $unit, 'label' => $label,
                        'source' => CatalogSource::KINDS[$row['source']?->kind ?? ''] ?? 'A source'];
                }
            }
        }

        return ['fact' => $fact, 'product' => $card->site_id ? ($products[$card->site_id] ?? null) : null, 'rows' => $rows,
            'choices' => $choices, 'products' => $products, 'added' => $card->kind === 'added' ? self::added($card, $company) : null];
    }

    /**
     * What an added statement rests on: its author's own words, who wrote
     * them and when. Two queries.
     *
     * @return array{quote: ?string, author: string, at: ?\Illuminate\Support\Carbon}
     */
    public static function added(Card $card, Tenant $company): array
    {
        $row = AdditionStatement::query()->where('tenant_id', $company->id)->where('card_id', $card->id)->first(['quote']);
        $by = User::query()->whereKey($card->added_by)->first(['id', 'name']);

        return ['quote' => $row?->quote, 'author' => $by?->name ?? 'A former colleague', 'at' => $card->created_at];
    }

    /**
     * A decision on an added answer to a family question can close (or, undone,
     * open again) that question's gap.
     */
    private static function regap(Card $card): void
    {
        if ($card->kind !== 'added') {
            return;
        }
        // An answer to a family question, or to a question a colleague sent from Ask (docs/ASK.md).
        if ($card->question === null && ! ($card->addition_id && \App\Models\Addition::query()->where('tenant_id', $card->tenant_id)
            ->whereKey($card->addition_id)->whereNotNull('asked_question_id')->exists())) {
            return;
        }
        $family = CatalogFamily::query()->where('tenant_id', $card->tenant_id)->find($card->catalog_family_id);
        if ($family) {
            Gaps::family($family);
        }
    }

    /**
     * The value a fact card is corrected to: a source's value picked from the
     * conflict, or typed. Returns the value, the unit, and the reason a pick
     * gives by itself.
     *
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private static function corrected(Fact $fact, array $input): array
    {
        $pick = (string) ($input['pick'] ?? '');
        if (preg_match('/^s(\d+)$/', $pick, $m)) {
            $link = FactSource::query()->where('tenant_id', $fact->tenant_id)->where('fact_id', $fact->id)->where('statement_id', (int) $m[1])->first();
            $statement = $link ? Statement::query()->where('tenant_id', $fact->tenant_id)->whereKey($link->statement_id)->first(['id', 'value', 'unit']) : null;
            if (! $statement) {
                self::fail('pick', 'That value is no longer among the sources. Choose another, or type the true value.');
            }
            $kind = CatalogSource::KINDS[$link->source_kind] ?? 'The source';

            return [(string) $statement->value, $statement->unit === '' ? null : $statement->unit, $kind.' has the true value.'];
        }
        $value = trim((string) ($input['value'] ?? ''));
        $unit = trim((string) ($input['unit'] ?? ''));
        if ($value === '') {
            self::fail('value', 'Write the true value.');
        }

        return [$value, $unit === '' ? null : $unit, null];
    }

    /** How the card reached the reviewer. */
    private static function reach(Card $card, User $user, Tenant $company, bool $behalf): string
    {
        if ($behalf) {
            return 'behalf';
        }
        if ((int) $card->assignee_id === $user->id) {
            return 'given';
        }

        return in_array($card->topic, $user->membershipIn($company)?->switches() ?? [], true) ? 'topic' : 'outside';
    }

    /** The fields of a card a decision changes, plain, so before and after compare. */
    private static function cardState(Card $card): array
    {
        $int = fn ($v) => $v === null ? null : (int) $v;

        return [
            'status' => $card->status, 'note' => $card->note, 'reviewed_at' => $card->reviewed_at?->toIso8601String(),
            'reviewed_by' => $int($card->reviewed_by), 'outcome' => $card->outcome, 'final_statement' => $card->final_statement,
            'assignee_id' => $int($card->assignee_id), 'assigned_by' => $int($card->assigned_by),
            'assigned_at' => $card->assigned_at?->toIso8601String(), 'assign_note' => $card->assign_note,
        ];
    }

    private static function fromState(array $state): array
    {
        return array_intersect_key($state, array_flip(['status', 'note', 'reviewed_at', 'reviewed_by', 'outcome', 'final_statement',
            'assignee_id', 'assigned_by', 'assigned_at', 'assign_note']));
    }

    private static function reason(?string $reason, bool $required): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            if ($required) {
                self::fail('why', 'Say why, so the next person understands.');
            }

            return null;
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            self::fail('why', 'The reason can have at most '.self::REASON_MAX.' characters.');
        }

        return $reason;
    }

    private static function join(?string $behalf, ?string $reason): ?string
    {
        $text = trim(implode(' ', array_filter([$behalf ? rtrim($behalf, '.').'.' : null, $reason])));

        return $text === '' ? null : mb_substr($text, 0, FactDesk::REASON_MAX);
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
