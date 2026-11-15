<?php

namespace App\Knowledge;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\TestRun;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Test (system plan B6, switch R3; architecture doc sections 7 "Test me" and
 * 9; docs/KNOWLEDGE.md "Review app, part 3"): a person of the company asks a
 * real customer question about a product family and sees what an answer from
 * the company's checked knowledge looks like, with its sources, then rates it
 * right, wrong or incomplete. Each question stays as a test case, the
 * regression set the advisor (S11) must pass.
 *
 * One answer, as the advisor will work, in three steps:
 *
 * 1. Retrieval in code, no AI: the family's specifications a person approved
 *    or corrected, and the answers to its family questions a colleague found
 *    true (drafted and added), scored by the words and product codes of the
 *    question. At most MAX_FACTS + MAX_ANSWERS go to the model.
 * 2. One model call (task test_answer, the person's own AI settings, plan
 *    8.7) that sees only those sources and answers in sentences, each naming
 *    the sources it rests on.
 * 3. A check in code: a sentence that names no source it was given, or has a
 *    figure neither its sources nor the question have, is removed (and shown
 *    as removed). The advisor will hand such an answer to a person instead.
 *
 * Staff-only knowledge (internal facts, drafted and added answers) is used and
 * marked, so the person sees what the public advisor could not say. The task
 * is internal: it runs only on a provider that may receive internal knowledge.
 *
 * Answering runs in the background (AnswerTestQuestion), one run per step.
 */
final class Testing
{
    public const QUESTION_MIN = 10;

    public const QUESTION_MAX = 500;

    public const NOTE_MAX = 500;

    /** Specifications and answers sent to the model at most. */
    public const MAX_FACTS = 30;

    public const MAX_ANSWERS = 10;

    /** Answers sent even when no word of the question matches them (they hold the family's selection knowledge). */
    public const MIN_ANSWERS = 4;

    /** Facts and answers read for one retrieval at most (memory and time stay bounded). */
    public const CANDIDATES_MAX = 4000;

    /** Sentences kept of one answer at most. */
    public const MAX_SENTENCES = 8;

    /** Questions a person may have waiting for an answer at once. */
    public const OPEN_MAX = 3;

    /** Answers a person may ask for in a day (AI cost). */
    public const DAY_MAX = 40;

    /** Seconds the answer may take, retries and fallback included (one job step). */
    public const AI_BUDGET = 38;

    public const JOB_TIMEOUT = 50;

    /** Seconds in which a job starts new answers (see Drafter::WINDOW). */
    public const WINDOW = 5;

    public static int $window = self::WINDOW;

    public const REASONS = [
        'empty' => 'Empty sentence',
        'no_source' => 'Names no source it was given',
        'figure' => 'Has a figure its sources do not have',
        'repeat' => 'Says the same as another sentence',
        'extra' => 'More sentences than one answer takes',
    ];

    /** Words that say nothing about what a customer needs. */
    private const STOP = ['the', 'and', 'for', 'with', 'can', 'does', 'did', 'what', 'which', 'who', 'how', 'when', 'where', 'why',
        'will', 'are', 'was', 'were', 'our', 'you', 'your', 'this', 'that', 'these', 'those', 'from', 'have', 'has', 'had', 'use',
        'any', 'into', 'out', 'about', 'would', 'should', 'could', 'there', 'they', 'them', 'then', 'than', 'its', 'need', 'want',
        'like', 'get', 'not', 'but', 'all', 'one', 'is', 'it', 'to', 'of', 'in', 'on', 'at', 'an', 'or', 'be', 'do', 'if',
        'my', 'me', 'we', 'us', 'so', 'as', 'by', 'up', 'no', 'yes', 'please', 'tell', 'know', 'some', 'more', 'most',
        'les', 'des', 'une', 'est', 'pour', 'avec', 'dans', 'sur', 'que', 'qui', 'pas'];

    /** Who asks test questions: active people of the company with R3. Not the Super Admin: the questions come from the company's own people, on their own AI settings. */
    public static function canTest(User $user, ?Tenant $company): bool
    {
        return $company !== null && (bool) $user->membershipIn($company)?->allows('R3');
    }

    /** Who sees the company's test questions and answers: R3, and the Super Admin inside the company. */
    public static function canSee(User $user, ?Tenant $company): bool
    {
        return $company !== null && ($user->is_super_admin || self::canTest($user, $company));
    }

    /**
     * Keep a new test question and start its first answer.
     *
     * @throws ValidationException
     */
    public static function ask(User $user, Tenant $company, CatalogFamily $family, ?int $siteId, string $question): TestRun
    {
        if (! self::canTest($user, $company) || $family->tenant_id !== $company->id) {
            self::fail('question', 'You cannot test the advisor in '.$company->name.'.');
        }
        $question = self::clean($question);
        if (mb_strlen($question) < self::QUESTION_MIN) {
            self::fail('question', 'Write the question as a customer would ask it, in a full sentence.');
        }
        if (mb_strlen($question) > self::QUESTION_MAX) {
            self::fail('question', 'A question can have at most '.self::QUESTION_MAX.' characters. Ask one thing at a time.');
        }
        if (! $family->current_export_id) {
            self::fail('question', 'This family has no products yet. Test it once the site has sent it.');
        }
        if ($siteId !== null && ! Adding::products($family)->has($siteId)) {
            self::fail('product', 'Choose a product of '.$family->name.', or the whole family.');
        }

        $run = DB::transaction(function () use ($user, $company, $family, $siteId, $question) {
            self::limits($user, $company);
            $case = TestQuestion::query()->create([
                'tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'site_id' => $siteId,
                'question' => $question, 'asked_by' => $user->id,
            ]);
            $run = self::newRun($case, $user);
            ActivityEntry::record('review.test_asked', $company, $case, after: [
                'family' => $family->name, 'question' => $question,
            ], actor: $user);

            return $run;
        });
        self::dispatch($company->id);

        return $run;
    }

    /**
     * Answer a test question again, from what the company knows now (a
     * regression run). Anyone of the company with R3 may.
     *
     * @throws ValidationException
     */
    public static function again(TestQuestion $case, User $user, Tenant $company): TestRun
    {
        if (! self::canTest($user, $company) || $case->tenant_id !== $company->id) {
            self::fail('question', 'You cannot test the advisor in '.$company->name.'.');
        }
        $run = DB::transaction(function () use ($case, $user, $company) {
            self::limits($user, $company);
            $case = TestQuestion::query()->where('tenant_id', $company->id)->whereKey($case->id)->lockForUpdate()->firstOrFail();
            if ($case->removed()) {
                self::fail('question', 'This question was taken out of the test set.');
            }
            if (TestRun::query()->where('tenant_id', $company->id)->where('test_case_id', $case->id)->whereIn('status', TestRun::BUSY)->exists()) {
                self::fail('question', 'This question is being answered already. Wait for that answer first.');
            }
            $run = self::newRun($case, $user);
            ActivityEntry::record('review.test_asked', $company, $case, after: [
                'family' => CatalogFamily::query()->whereKey($case->catalog_family_id)->value('name'), 'question' => $case->question,
                'answer' => '#'.$case->runs,
            ], actor: $user);

            return $run;
        });
        self::dispatch($company->id);

        return $run;
    }

    /** Answer a run that failed or waited for AI again (the person who asked it). */
    public static function retry(TestRun $run, User $user, Tenant $company): bool
    {
        $done = DB::transaction(function () use ($run, $user, $company) {
            $run = TestRun::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! in_array($run->status, ['failed', 'waiting'], true)) {
                return false;
            }
            $run->forceFill(['status' => 'queued', 'attempts' => 0, 'next_at' => null, 'error' => null])->save();

            return true;
        });
        if ($done) {
            self::dispatch($company->id);
        }

        return $done;
    }

    /**
     * The person who asked rates the answer: right, wrong or incomplete (with
     * what is wrong or missing). They can change it. The latest rated run is
     * the case's verdict; a wrong or incomplete one is a gap of the family.
     *
     * @throws ValidationException
     */
    public static function rate(TestRun $run, User $user, Tenant $company, string $rating, ?string $note): void
    {
        if (! array_key_exists($rating, TestQuestion::RATINGS)) {
            self::fail('rating', 'Choose right, incomplete or wrong.');
        }
        $note = self::clean((string) $note);
        if (in_array($rating, TestQuestion::NOT_RIGHT, true) && mb_strlen($note) < 3) {
            self::fail('note', $rating === 'wrong' ? 'Say what is wrong, and what a right answer would say.' : 'Say what is missing from the answer.');
        }
        if (mb_strlen($note) > self::NOTE_MAX) {
            self::fail('note', 'The note can have at most '.self::NOTE_MAX.' characters.');
        }
        $note = $note === '' ? null : $note;

        $family = DB::transaction(function () use ($run, $user, $company, $rating, $note) {
            $run = TestRun::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if ($run->status !== 'done') {
                self::fail('rating', 'This answer is not ready to rate.');
            }
            if (! self::canTest($user, $company)) {
                self::fail('rating', 'You can no longer test the advisor in '.$company->name.'.');
            }
            $case = TestQuestion::query()->where('tenant_id', $company->id)->whereKey($run->test_case_id)->lockForUpdate()->firstOrFail();
            if ($case->removed()) {
                self::fail('rating', 'This question was taken out of the test set.');
            }
            if ($run->rating === $rating && $run->note === $note) {
                return null;
            }
            $before = $run->rating;
            $now = now();
            $run->forceFill(['rating' => $rating, 'note' => $note, 'rated_by' => $user->id, 'rated_at' => $now])->save();
            if ($case->rated_run_id === null || $run->id >= $case->rated_run_id) {
                $case->forceFill(['rating' => $rating, 'note' => $note, 'rated_run_id' => $run->id, 'rated_at' => $now])->save();
            }
            ActivityEntry::record('review.test_rated', $company, $case, before: $before ? ['rating' => TestQuestion::RATINGS[$before]] : [], after: [
                'question' => $case->question, 'rating' => TestQuestion::RATINGS[$rating],
            ] + ($note ? ['wrong_or_missing' => $note] : []), actor: $user);

            return CatalogFamily::query()->where('tenant_id', $company->id)->find($case->catalog_family_id);
        });
        if ($family) {
            Gaps::family($family);
        }
    }

    /** Take a question out of the test set (the person who asked it). Its runs stay, for the record. */
    public static function remove(TestQuestion $case, User $user, Tenant $company): bool
    {
        $family = DB::transaction(function () use ($case, $user, $company) {
            $case = TestQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)->whereKey($case->id)->lockForUpdate()->firstOrFail();
            if ($case->removed()) {
                return null;
            }
            $case->forceFill(['removed_at' => now(), 'removed_by' => $user->id])->save();
            // Nothing waits for an answer any more.
            TestRun::query()->where('tenant_id', $company->id)->where('test_case_id', $case->id)->whereIn('status', ['queued', 'waiting', 'failed'])
                ->update(['status' => 'failed', 'error' => 'The question was taken out of the test set.', 'next_at' => null, 'updated_at' => now()]);
            ActivityEntry::record('review.test_removed', $company, $case, after: ['question' => $case->question], actor: $user);

            return CatalogFamily::query()->where('tenant_id', $company->id)->find($case->catalog_family_id);
        });
        if ($family) {
            Gaps::family($family);
        }

        return $family !== null;
    }

    /** Start the background answers of a company's waiting runs. */
    public static function dispatch(int $tenant): void
    {
        \App\Jobs\AnswerTestQuestion::dispatch($tenant);
    }

    /** Answer runs of a company for WINDOW seconds. True when more is due. */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('testing:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $run = self::next($tenant);
                if (! $run) {
                    return false;
                }
                self::step($run);
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::next($tenant) !== null;
        } finally {
            $lock->release();
        }
    }

    public static function next(int $tenant): ?TestRun
    {
        return TestRun::query()->where('tenant_id', $tenant)->whereIn('status', TestRun::BUSY)
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderBy('id')->first();
    }

    /**
     * Answer one run.
     *
     * @return string done, retry, failed or waiting
     */
    public static function step(TestRun $run): string
    {
        if ($run->attempts >= TestRun::ATTEMPTS) {
            return self::finish($run, 'failed', 'It stopped '.TestRun::ATTEMPTS.' times while it was being answered.');
        }
        $run->forceFill(['status' => 'running', 'attempts' => $run->attempts + 1])->save();

        try {
            $case = TestQuestion::query()->where('tenant_id', $run->tenant_id)->find($run->test_case_id);
            if (! $case || $case->removed()) {
                return self::finish($run, 'failed', 'The question was taken out of the test set.');
            }
            $membership = Membership::query()->where('tenant_id', $run->tenant_id)->where('user_id', $run->user_id)->first();
            if (! $membership?->allows('R3')) {
                return self::finish($run, 'failed', 'You can no longer test the advisor in this company.');
            }
            $family = CatalogFamily::query()->where('tenant_id', $run->tenant_id)->find($case->catalog_family_id);
            if (! $family || ! $family->current_export_id) {
                return self::finish($run, 'failed', 'The family or its products are gone.');
            }
            $products = Adding::products($family);
            $focus = $case->site_id ? $products[$case->site_id] ?? null : null;
            if ($case->site_id && ! $focus) {
                return self::finish($run, 'failed', 'The product is no longer in the family.');
            }

            $sources = self::sources($family, $case->question, $case->site_id);
            if ($sources === []) {
                // Nothing checked to answer from: no AI call, no cost.
                return self::save($run, $case, $sources, ['answered' => false, 'sentences' => [], 'handoff' => false,
                    'missing' => 'Nobody has checked a specification or an answer of '.($focus ? 'this product' : 'this family').' yet.'], null);
            }

            $result = app(TaskRunner::class)->personal($membership, 'test_answer', [
                'family' => $family->name,
                'about' => $focus ? self::line(trim($focus->sku.' '.$focus->title)) : 'The whole family',
                'question' => $case->question,
                'sources' => array_map(fn (array $s) => ['id' => $s['ref'], 'kind' => $s['type'] === 'spec' ? 'specification' : 'answer', 'text' => $s['text']], $sources),
            ], budget: self::AI_BUDGET);

            if (! $result->ok) {
                if ($result->paused || self::aiUnavailable($result)) {
                    $run->forceFill(['status' => 'waiting', 'attempts' => 0, 'next_at' => null, 'error' => mb_substr((string) $result->error, 0, 255),
                        'cost' => (float) $run->cost + $result->cost(), 'last_run' => $result->run])->save();

                    return 'waiting';
                }

                return self::requeue($run, (string) $result->error, $result->cost(), $result->run);
            }

            return self::save($run, $case, $sources, $result->data, $result);
        } catch (Throwable $e) {
            report($e);

            return self::requeue($run, 'Unexpected error while answering: '.mb_substr($e->getMessage(), 0, 150), 0.0, null);
        }
    }

    /**
     * What the answer may rest on (no AI): the family's checked specifications
     * and its answers found true, best matches first.
     *
     * @return list<array{ref: string, type: string, id: int, site_id: ?int, label: string, text: string, public: bool}>
     */
    public static function sources(CatalogFamily $family, string $question, ?int $siteId): array
    {
        $tenant = $family->tenant_id;
        $products = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', (int) $family->current_export_id)
            ->get(['site_id', 'sku', 'title'])->keyBy('site_id');
        $words = self::tokens($question);
        $plainQuestion = ' '.self::plain($question).' ';

        // Products the question names by their code.
        $named = [];
        foreach ($products as $id => $item) {
            $code = self::plain((string) $item->sku);
            if ($code !== '' && mb_strlen($code) >= 3 && str_contains($plainQuestion, ' '.$code.' ')) {
                $named[(int) $id] = true;
            }
        }
        // "MT-100 tag", with the code first unless the title already has it.
        $name = function (?int $id) use ($products): string {
            if ($id === null || ! isset($products[$id])) {
                return '';
            }
            $sku = self::line((string) $products[$id]->sku);
            $title = self::line((string) $products[$id]->title);

            return $sku !== '' && ! str_contains(mb_strtolower($title), mb_strtolower($sku)) ? trim($sku.' '.$title) : ($title !== '' ? $title : $sku);
        };

        $facts = Fact::query()->where('tenant_id', $tenant)->whereIn('status', Fact::SETTLED)
            ->when($siteId !== null, fn ($q) => $q->where('site_id', $siteId),
                fn ($q) => $q->whereIn('site_id', CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', (int) $family->current_export_id)))
            ->orderBy('id')->limit(self::CANDIDATES_MAX)
            ->get(['id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'own_value', 'own_unit', 'visibility']);

        $scored = [];
        foreach ($facts as $fact) {
            $text = mb_substr(($name((int) $fact->site_id) !== '' ? $name((int) $fact->site_id).': ' : '').self::line($fact->attribute).': '.self::line($fact->current()), 0, 400);
            $score = self::score($words, self::tokens($fact->attribute.' '.$fact->current()), 2)
                + self::score($words, self::tokens($name((int) $fact->site_id)), 1)
                + (isset($named[(int) $fact->site_id]) ? 3 : 0);
            $scored[] = ['score' => $score, 'row' => ['type' => 'spec', 'id' => $fact->id, 'site_id' => (int) $fact->site_id,
                'label' => $name((int) $fact->site_id) ?: 'Product #'.$fact->site_id, 'text' => $text, 'public' => $fact->visibility === 'public']];
        }
        // A question that names products by code is about those products only; facts of a chosen product count even when no word matches.
        $wanted = fn (array $s) => $s['score'] > 0 && ($named === [] || isset($named[$s['row']['site_id']]));
        $chosenFacts = collect($scored)->filter($siteId !== null && $words === [] ? fn () => true : $wanted)
            ->sortByDesc('score')->take(self::MAX_FACTS)->pluck('row')->all();

        $cards = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->whereIn('kind', Card::TEXT_KINDS)
            ->where('status', 'done')->whereIn('outcome', FamilySummary::KNOWN)
            ->when($siteId !== null, fn ($q) => $q->where(fn ($w) => $w->whereNull('site_id')->orWhere('site_id', $siteId)))
            ->orderByDesc('reviewed_at')->orderByDesc('id')->limit(self::CANDIDATES_MAX / 8)
            ->get(['id', 'kind', 'question', 'site_id', 'statement', 'final_statement']);
        $answers = [];
        foreach ($cards as $i => $card) {
            $statement = self::line((string) ($card->final_statement ?: $card->statement));
            $label = $card->question ? Questions::text($card->question) : 'About the family';
            $score = self::score($words, self::tokens($statement), 2) + self::score($words, self::tokens($label.' '.$name($card->site_id ? (int) $card->site_id : null)), 1)
                + ($card->site_id && isset($named[(int) $card->site_id]) ? 3 : 0);
            $answers[] = ['score' => $score, 'order' => $i, 'row' => ['type' => 'answer', 'id' => $card->id, 'site_id' => $card->site_id ? (int) $card->site_id : null,
                'label' => $label, 'text' => mb_substr($statement, 0, 600), 'public' => false]];
        }
        $answers = collect($answers)->sortBy([['score', 'desc'], ['order', 'asc']])->values();
        $matched = $answers->where('score', '>', 0)->count();
        $chosenAnswers = $answers->take(max(min($matched, self::MAX_ANSWERS), min(self::MIN_ANSWERS, $answers->count())))->pluck('row')->all();

        $out = [];
        foreach (array_merge($chosenFacts, $chosenAnswers) as $i => $row) {
            $out[] = ['ref' => 's'.($i + 1)] + $row;
        }

        return $out;
    }

    /**
     * The check of an answer in code (no AI): each sentence must name a source
     * it was given, and every figure in it must be in those sources or in the
     * question.
     *
     * @param  list<array>  $sources  as sources() returns them
     * @return array{sentences: list<array{text: string, sources: list<string>}>, removed: list<array{text: string, reason: string}>}
     */
    public static function check(array $sentences, array $sources, string $question): array
    {
        $byRef = [];
        foreach ($sources as $s) {
            $byRef[$s['ref']] = $s;
        }
        $kept = [];
        $removed = [];
        $seen = [];
        $questionNumbers = QuoteCheck::numbers(QuoteCheck::normalize($question));
        foreach (array_slice($sentences, 0, 20) as $item) {
            $text = mb_substr(self::clean(is_array($item) ? (string) ($item['text'] ?? '') : ''), 0, 600);
            $refs = is_array($item) && is_array($item['sources'] ?? null) ? $item['sources'] : [];
            $refs = array_values(array_unique(array_filter(array_map(fn ($r) => is_string($r) ? trim($r) : '', $refs), fn ($r) => isset($byRef[$r]))));
            $held = implode(' ', array_map(fn ($r) => $byRef[$r]['text'].' '.$byRef[$r]['label'], $refs));
            $plain = self::plain($text);

            $reason = match (true) {
                $text === '' => 'empty',
                $refs === [] => 'no_source',
                ! self::figuresHeld($text, $held, $questionNumbers) => 'figure',
                isset($seen[$plain]) => 'repeat',
                count($kept) >= self::MAX_SENTENCES => 'extra',
                default => null,
            };
            if ($reason !== null) {
                $removed[] = ['text' => $text === '' ? '(empty)' : $text, 'reason' => $reason];

                continue;
            }
            $seen[$plain] = true;
            $kept[] = ['text' => $text, 'sources' => $refs];
        }

        return ['sentences' => $kept, 'removed' => $removed];
    }

    /**
     * The company's test questions, newest first, with their latest run's
     * state. Two queries.
     *
     * @return Collection<int, TestQuestion>
     */
    public static function questions(int $tenant, ?int $familyId = null, ?int $askedBy = null, int $limit = 30): Collection
    {
        $cases = TestQuestion::query()->where('tenant_id', $tenant)->whereNull('removed_at')
            ->when($familyId, fn ($q) => $q->where('catalog_family_id', $familyId))
            ->when($askedBy, fn ($q) => $q->where('asked_by', $askedBy))
            ->orderByDesc('id')->limit($limit)->get();
        $runs = TestRun::query()->where('tenant_id', $tenant)->whereIn('id', $cases->pluck('last_run_id')->filter())
            ->get(['id', 'test_case_id', 'status', 'answered', 'rating', 'user_id'])->keyBy('id');
        $cases->each(fn (TestQuestion $c) => $c->setRelation('lastRun', $runs[$c->last_run_id] ?? null));

        return $cases;
    }

    /**
     * A family's test questions by verdict, for the family summary. One query.
     *
     * @return array{total: int, right: int, incomplete: int, wrong: int, unrated: int}
     */
    public static function counts(int $tenant, int $familyId): array
    {
        $row = TestQuestion::query()->where('tenant_id', $tenant)->where('catalog_family_id', $familyId)->whereNull('removed_at')->toBase()
            ->selectRaw('count(*) as total')
            ->selectRaw("sum(case when rating = 'right' then 1 else 0 end) as r")
            ->selectRaw("sum(case when rating = 'incomplete' then 1 else 0 end) as i")
            ->selectRaw("sum(case when rating = 'wrong' then 1 else 0 end) as w")
            ->first();
        $total = (int) ($row->total ?? 0);

        return ['total' => $total, 'right' => (int) $row->r, 'incomplete' => (int) $row->i, 'wrong' => (int) $row->w,
            'unrated' => $total - (int) $row->r - (int) $row->i - (int) $row->w];
    }

    /** Busy and daily limits of a person, under a lock on their row (two quick presses cannot pass together). */
    private static function limits(User $user, Tenant $company): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first();
        $mine = TestRun::query()->where('tenant_id', $company->id)->where('user_id', $user->id);
        if ((clone $mine)->whereIn('status', TestRun::BUSY)->count() >= self::OPEN_MAX) {
            self::fail('question', 'You have '.self::OPEN_MAX.' questions being answered. Wait for one of them first.');
        }
        if ((clone $mine)->where('created_at', '>=', now()->subDay())->count() >= self::DAY_MAX) {
            self::fail('question', 'You asked for '.self::DAY_MAX.' answers in the last 24 hours, the most for a day. Try again tomorrow.');
        }
    }

    private static function newRun(TestQuestion $case, User $user): TestRun
    {
        $run = TestRun::query()->create([
            'tenant_id' => $case->tenant_id, 'test_case_id' => $case->id, 'user_id' => $user->id, 'status' => 'queued',
            'prompt_version' => Tasks::get('test_answer')['version'],
        ]);
        $case->forceFill(['last_run_id' => $run->id, 'runs' => $case->runs + 1])->save();

        return $run;
    }

    /** @param list<array> $sources */
    private static function save(TestRun $run, TestQuestion $case, array $sources, ?array $data, ?TaskRun $result): string
    {
        $checked = self::check(is_array($data['sentences'] ?? null) ? $data['sentences'] : [], $sources, $case->question);
        $answered = (bool) ($data['answered'] ?? false) && $checked['sentences'] !== [];
        $missing = trim(self::clean((string) ($data['missing'] ?? '')));
        if ((bool) ($data['answered'] ?? false) && $checked['sentences'] === []) {
            $missing = 'No sentence of the answer passed the check, so it would not be shown to a customer.';
        }
        $run->forceFill([
            'status' => 'done', 'answered' => $answered, 'handoff' => (bool) ($data['handoff'] ?? false),
            'sentences' => $checked['sentences'], 'removed' => $checked['removed'], 'sources' => $sources,
            'missing' => $missing === '' ? null : mb_substr($missing, 0, 500),
            'cost' => (float) $run->cost + ($result?->cost() ?? 0.0), 'last_run' => $result?->run ?? $run->last_run,
            'attempts' => 0, 'next_at' => null, 'error' => null, 'done_at' => now(),
        ])->save();

        return 'done';
    }

    /** Every number of the sentence is in its sources (with the product's name and code) or in the question. */
    private static function figuresHeld(string $sentence, string $held, array $questionNumbers): bool
    {
        $have = array_merge(QuoteCheck::numbers(QuoteCheck::normalize($held)), $questionNumbers);
        foreach (QuoteCheck::numbers(QuoteCheck::normalize($sentence)) as $number) {
            if (! in_array($number, $have, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the words and numbers that carry meaning, plain, a final "s" or "es" out */
    public static function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-\.]*/u', QuoteCheck::normalize($text), $m);
        $out = [];
        foreach ($m[0] as $word) {
            $word = rtrim($word, '.-');
            if ($word === '' || in_array($word, self::STOP, true) || (mb_strlen($word) < 3 && ! preg_match('/\d/', $word))) {
                continue;
            }
            $out[] = (string) preg_replace('/(?<=\p{L}{3})(es|s)$/u', '', $word);
        }

        return array_values(array_unique($out));
    }

    /** How many of the question's words the text has, times the weight. */
    private static function score(array $question, array $text, int $weight): int
    {
        return $question === [] ? 0 : count(array_intersect($question, $text)) * $weight;
    }

    private static function plain(string $text): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text)));
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Control characters out, one line. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text)));
    }

    private static function aiUnavailable(TaskRun $run): bool
    {
        return $run->capped || ($run->calls !== [] && collect($run->calls)->every(fn ($call) => $call->outcome === 'blocked'));
    }

    private static function requeue(TestRun $run, string $error, float $cost, ?string $aiRun): string
    {
        $failed = $run->attempts >= TestRun::ATTEMPTS;
        $run->forceFill([
            'status' => $failed ? 'failed' : 'queued', 'error' => mb_substr($error, 0, 255), 'cost' => (float) $run->cost + $cost,
            'last_run' => $aiRun ?? $run->last_run, 'next_at' => $failed ? null : now()->addMinutes(TestRun::RETRY_MINUTES),
        ])->save();

        return $failed ? 'failed' : 'retry';
    }

    private static function finish(TestRun $run, string $status, string $error): string
    {
        $run->forceFill(['status' => $status, 'error' => mb_substr($error, 0, 255), 'next_at' => null])->save();

        return $status;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
