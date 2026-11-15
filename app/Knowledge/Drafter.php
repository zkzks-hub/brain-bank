<?php

namespace App\Knowledge;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\CardFact;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Draft;
use App\Models\Fact;
use App\Models\FactSource;
use App\Models\Statement;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tier B drafts (architecture doc section 6, step 6; docs/KNOWLEDGE.md,
 * part 3). Each family question (Questions) is one draft_selection_knowledge
 * request with the family's facts. Every answer that comes back is checked
 * in code before it becomes a card:
 *
 * - it names at least one fact, and only facts it was given;
 * - every figure in it is in one of those facts;
 * - each of those facts has verified quotes (only facts with a verified
 *   statement that gives their value are sent).
 *
 * So no drafted answer reaches a person without a verified quote behind it.
 * Facts whose sources disagree are not sent: they are cards of their own.
 *
 * Work is done one question per step by DraftAnswers, under a lock per
 * company, and saved after each question, so a stopped worker loses at most
 * the question it was on.
 */
final class Drafter
{
    /** Seconds in which the job starts new questions (see Extractor::WINDOW). */
    public const WINDOW = 5;

    /** Seconds one question's AI request may take, retries and fallback included. */
    public const AI_BUDGET = 38;

    public const JOB_TIMEOUT = 50;

    /** Facts sent with each question at most: words first (uses, limits, compatibility), then specs. */
    public const MAX_FACTS = 120;

    /** Products listed with each question at most. */
    public const MAX_PRODUCTS = 60;

    /** Characters of a quote sent. */
    public const QUOTE_CHARS = 240;

    public static int $window = self::WINDOW;

    /**
     * Draft the family's questions (again). Answers waiting for review are
     * replaced question by question as new ones come; reviewed ones stay. A
     * drafting that failed or waited for AI goes on where it stopped.
     *
     * @return string queued, busy, no_export or no_facts
     */
    public static function queue(CatalogFamily $family, ?User $user): string
    {
        if (! $family->current_export_id) {
            return 'no_export';
        }
        if (self::facts($family->tenant_id, $family->current_export_id) === []) {
            return 'no_facts';
        }
        $draft = Draft::query()->where('tenant_id', $family->tenant_id)->where('catalog_family_id', $family->id)->first();
        if ($draft?->busy()) {
            return 'busy';
        }
        // A drafting that failed or waited for AI goes on from the question it stopped at.
        if ($draft && in_array($draft->status, ['failed', 'waiting'], true) && $draft->catalog_export_id === $family->current_export_id) {
            $draft->forceFill(['status' => 'queued', 'attempts' => 0, 'next_at' => null, 'error' => null, 'requested_by' => $user?->id, 'finished_at' => null])->save();

            return 'queued';
        }
        Draft::query()->updateOrCreate(['tenant_id' => $family->tenant_id, 'catalog_family_id' => $family->id], [
            'catalog_export_id' => $family->current_export_id, 'status' => 'queued', 'plan' => Questions::keys(), 'questions_done' => 0,
            'facts' => 0, 'found' => 0, 'kept' => 0, 'dropped' => 0, 'notes' => null, 'cost' => 0, 'last_run' => null,
            'prompt_version' => Tasks::get('draft_selection_knowledge')['version'], 'attempts' => 0, 'next_at' => null, 'error' => null,
            'requested_by' => $user?->id, 'started_at' => null, 'finished_at' => null,
        ]);

        return 'queued';
    }

    /** Log the request and start the work. */
    public static function requested(CatalogFamily $family, string $result, ?User $user): void
    {
        ActivityEntry::record('knowledge.drafting_requested', $family->tenant, $family, after: ['family' => $family->name, 'questions' => count(Questions::ALL)], actor: $user);
        if (in_array($result, ['queued', 'busy'], true)) {
            \App\Jobs\DraftAnswers::dispatch($family->tenant_id);
        }
    }

    /** Draft questions of a company for WINDOW seconds. True when more is due. */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('draft:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $draft = self::next($tenant);
                if (! $draft || self::step($draft) === 'waiting') {
                    return false;
                }
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::next($tenant) !== null;
        } finally {
            $lock->release();
        }
    }

    public static function next(int $tenant): ?Draft
    {
        return Draft::query()->where('tenant_id', $tenant)->whereIn('status', ['running', 'queued'])
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderByRaw("status = 'running' desc")->orderBy('id')->first();
    }

    /**
     * Draft the next question of a family.
     *
     * @return string question, done, failed, retry or waiting
     */
    public static function step(Draft $draft): string
    {
        if ($draft->attempts >= Draft::ATTEMPTS) {
            return self::fail($draft, 'Stopped '.Draft::ATTEMPTS.' times while drafting question '.($draft->questions_done + 1).'.');
        }
        $draft->forceFill(['status' => 'running', 'attempts' => $draft->attempts + 1, 'started_at' => $draft->started_at ?? now()])->save();

        try {
            $family = CatalogFamily::query()->where('tenant_id', $draft->tenant_id)->find($draft->catalog_family_id);
            if (! $family || ! $family->current_export_id) {
                return self::fail($draft, 'The family or its export is gone.');
            }
            $question = $draft->plan[$draft->questions_done] ?? null;
            if ($question === null || ! Questions::exists($question)) {
                $draft->forceFill(['status' => 'done', 'attempts' => 0, 'finished_at' => now()])->save();

                return 'done';
            }
            $facts = self::facts($draft->tenant_id, $family->current_export_id);
            if ($facts === []) {
                return self::fail($draft, 'The family has no facts to draft from any more.');
            }

            $run = app(TaskRunner::class)->run('draft_selection_knowledge', [
                'family' => $family->name,
                'products' => self::products($draft->tenant_id, $family->current_export_id),
                'question' => Questions::text($question).' ('.Questions::hint($question).')',
                'facts' => implode("\n", array_column($facts, 'line')),
            ], Tenant::query()->find($draft->tenant_id), budget: self::AI_BUDGET);

            if (! $run->ok) {
                if (self::aiUnavailable($run)) {
                    $draft->forceFill(['status' => 'waiting', 'attempts' => 0, 'error' => mb_substr((string) $run->error, 0, 255),
                        'cost' => (float) $draft->cost + $run->cost(), 'last_run' => $run->run])->save();

                    return 'waiting';
                }

                return self::retry($draft, Questions::text($question).' '.$run->error, $run->cost(), $run->run);
            }

            return self::save($draft, $family, $question, $facts, $run);
        } catch (Throwable $e) {
            report($e);

            return self::retry($draft, 'Unexpected error while drafting: '.mb_substr($e->getMessage(), 0, 150), 0.0, null);
        }
    }

    /**
     * Check the answers and replace the question's waiting cards with the kept ones.
     *
     * @param  array<string, array{fact_id: int, line: string, text: string}>  $facts
     */
    private static function save(Draft $draft, CatalogFamily $family, string $question, array $facts, TaskRun $run): string
    {
        $answers = is_array($run->data['answers'] ?? null) ? $run->data['answers'] : [];
        $checked = self::check($answers, $facts);
        $missing = trim((string) ($run->data['missing'] ?? ''));
        $tenant = $draft->tenant_id;
        $now = now();
        $last = $draft->questions_done + 1 >= count($draft->plan);

        DB::transaction(function () use ($draft, $family, $question, $checked, $missing, $run, $tenant, $now, $last, $facts) {
            // Answers to this question that nobody reviewed make way for the new ones.
            $old = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $family->id)->where('kind', 'draft')
                ->where('question', $question)->whereNull('reviewed_at')->lockForUpdate()->pluck('id')->all();
            if ($old !== []) {
                CardFact::query()->where('tenant_id', $tenant)->whereIn('card_id', $old)->delete();
                Card::query()->where('tenant_id', $tenant)->whereIn('id', $old)->delete();
            }
            $topic = Questions::topic($question);
            foreach ($checked['kept'] as $answer) {
                $key = hash('sha256', 'draft:'.$family->id.':'.$question.':'.self::plain($answer['statement']));
                if (Card::query()->where('tenant_id', $tenant)->where('card_key', $key)->exists()) {
                    continue; // a person already reviewed this same answer
                }
                $card = Card::query()->forceCreate([
                    'tenant_id' => $tenant, 'catalog_family_id' => $family->id, 'card_key' => $key, 'kind' => 'draft', 'topic' => $topic,
                    'lane' => 3, 'question' => $question, 'statement' => $answer['statement'], 'status' => 'open', 'draft_id' => $draft->id,
                    'signature' => hash('sha256', $answer['statement'].'|'.implode(',', $answer['facts'])), 'opened_at' => $now,
                ]);
                CardFact::query()->insert(array_map(fn ($id) => ['tenant_id' => $tenant, 'card_id' => $card->id, 'fact_id' => $id], $answer['facts']));
            }
            $notes = $draft->notes ?? [];
            $notes[$question] = ['missing' => $missing !== '' ? mb_substr($missing, 0, 300) : null, 'dropped' => array_slice($checked['dropped'], 0, 4)];
            $draft->forceFill([
                'questions_done' => $draft->questions_done + 1, 'facts' => count($facts), 'found' => $draft->found + count($checked['kept']) + count($checked['dropped']),
                'kept' => $draft->kept + count($checked['kept']), 'dropped' => $draft->dropped + count($checked['dropped']), 'notes' => $notes,
                'cost' => (float) $draft->cost + $run->cost(), 'last_run' => $run->run, 'attempts' => 0, 'next_at' => null, 'error' => null,
                'status' => $last ? 'done' : 'running', 'finished_at' => $last ? $now : null,
            ])->save();
        });
        Gaps::family($family); // a question the facts cannot answer is a gap (part 3)

        return $last ? 'done' : 'question';
    }

    /**
     * The deterministic check of drafted answers.
     *
     * @param  array<string, array{fact_id: int, line: string, text: string}>  $facts  by the id the model saw ("F12")
     * @return array{kept: list<array{statement: string, facts: list<int>}>, dropped: list<array{statement: string, reason: string}>}
     */
    public static function check(array $answers, array $facts): array
    {
        $kept = [];
        $dropped = [];
        $seen = [];
        foreach ($answers as $answer) {
            $statement = trim((string) preg_replace('/\s+/u', ' ', (string) ($answer['statement'] ?? '')));
            $statement = mb_substr($statement, 0, 600);
            $ids = array_values(array_unique(array_map(fn ($id) => strtoupper(trim((string) $id)), is_array($answer['fact_ids'] ?? null) ? $answer['fact_ids'] : [])));
            $reason = match (true) {
                $statement === '' => 'empty',
                $ids === [] => 'no_fact',
                array_diff($ids, array_keys($facts)) !== [] => 'unknown_fact',
                ! self::figuresHeld($statement, array_map(fn ($id) => $facts[$id]['text'], $ids)) => 'number_missing',
                isset($seen[self::plain($statement)]) => 'repeat',
                count($kept) >= Draft::MAX_ANSWERS => 'extra',
                default => null,
            };
            if ($reason) {
                $dropped[] = ['statement' => mb_substr($statement, 0, 300), 'reason' => $reason];

                continue;
            }
            $seen[self::plain($statement)] = true;
            $factIds = array_map(fn ($id) => $facts[$id]['fact_id'], $ids);
            sort($factIds);
            $kept[] = ['statement' => $statement, 'facts' => $factIds];
        }

        return ['kept' => $kept, 'dropped' => $dropped];
    }

    /** Every number of the answer is a number of one of its facts (value, unit, name, quote or product code). */
    private static function figuresHeld(string $statement, array $texts): bool
    {
        $held = QuoteCheck::numbers(implode(' ', $texts));
        foreach (QuoteCheck::numbers($statement) as $number) {
            if (! in_array($number, $held, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The facts sent with each question: those whose sources do not disagree
     * and that have a verified statement giving their value, words first,
     * then specs that two sources agree on, then the rest; at most MAX_FACTS.
     *
     * @return array<string, array{fact_id: int, line: string, text: string}> by "F<id>"
     */
    public static function facts(int $tenant, int $exportId): array
    {
        $items = CatalogItem::query()->select('site_id')->where('tenant_id', $tenant)->where('catalog_export_id', $exportId);
        // Facts the sources agree on, or a conflict a person settled; never one a person rejected.
        // A correction is sent as the person's value, without a quote of the sources (which say something else).
        $facts = Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $items)->where('status', '!=', 'rejected')
            ->where(fn ($q) => $q->where('status', 'corrected')->orWhere(fn ($q) => $q
                ->where(fn ($q) => $q->whereIn('agreement', ['single', 'agree'])->orWhere(fn ($q) => $q->where('agreement', 'conflict')->where('status', 'approved')))
                ->whereExists(fn ($q) => $q->from('fact_sources')->whereColumn('fact_sources.fact_id', 'facts.id')
                    ->where('fact_sources.tenant_id', $tenant)->where('fact_sources.agrees', true))))
            ->orderByRaw("kind = 'spec'")->orderByRaw("status in ('approved', 'corrected') desc")->orderByRaw("agreement = 'agree' desc")->orderByDesc('top_rank')->orderBy('id')
            ->limit(self::MAX_FACTS)->get(['id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'own_value', 'own_unit', 'status']);
        if ($facts->isEmpty()) {
            return [];
        }

        // The best quote of each: from the highest-ranked source that gives the fact's value.
        $links = FactSource::query()->where('tenant_id', $tenant)->whereIn('fact_id', $facts->pluck('id'))->where('agrees', true)
            ->orderByDesc('rank')->orderBy('statement_id')->get(['fact_id', 'statement_id'])->unique('fact_id')->keyBy('fact_id');
        $quotes = Statement::query()->where('tenant_id', $tenant)->whereIn('id', $links->pluck('statement_id'))->where('result', 'verified')
            ->pluck('quote', 'id');
        $codes = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)->whereIn('site_id', $facts->pluck('site_id')->unique())
            ->get(['site_id', 'sku', 'title'])->keyBy('site_id');

        $out = [];
        foreach ($facts as $fact) {
            $quote = $quotes[$links[$fact->id]->statement_id ?? 0] ?? null;
            if ($fact->status === 'corrected') {
                $quote = 'Corrected by the company';
            } elseif ($quote === null) {
                continue; // no verified quote: never sent
            }
            $item = $codes[$fact->site_id] ?? null;
            $code = $item?->sku ?: '#'.$fact->site_id;
            $says = $fact->attribute.': '.$fact->current();
            $quote = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $quote)), 0, self::QUOTE_CHARS);
            $out['F'.$fact->id] = [
                'fact_id' => $fact->id,
                'line' => 'F'.$fact->id.' | '.self::cell($code).' | '.(Statement::KINDS[$fact->kind] ?? 'Other').' | '.self::cell($says).' | "'.self::cell($quote).'"',
                'text' => implode(' ', [$says, $quote, $code, (string) $item?->title]),
            ];
        }

        return $out;
    }

    private static function products(int $tenant, int $exportId): string
    {
        $items = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)->orderBy('id')
            ->limit(self::MAX_PRODUCTS + 1)->get(['sku', 'title']);
        $lines = $items->take(self::MAX_PRODUCTS)->map(fn ($i) => trim(self::cell((string) $i->sku).' '.self::cell((string) $i->title)))->all();
        if ($items->count() > self::MAX_PRODUCTS) {
            $lines[] = '(more products not listed)';
        }

        return implode("\n", $lines);
    }

    /** One line, no column separator. */
    private static function cell(string $text): string
    {
        return trim(str_replace('|', '/', (string) preg_replace('/\s+/u', ' ', $text)));
    }

    private static function plain(string $statement): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $statement)));
    }

    private static function aiUnavailable(TaskRun $run): bool
    {
        return $run->capped || ($run->calls !== [] && collect($run->calls)->every(fn ($call) => $call->outcome === 'blocked'));
    }

    private static function retry(Draft $draft, string $error, float $cost, ?string $run): string
    {
        $failed = $draft->attempts >= Draft::ATTEMPTS;
        $draft->forceFill([
            'status' => $failed ? 'failed' : 'queued', 'error' => mb_substr($error, 0, 255), 'cost' => (float) $draft->cost + $cost,
            'last_run' => $run ?? $draft->last_run, 'next_at' => $failed ? null : now()->addMinutes(Draft::RETRY_MINUTES),
            'finished_at' => $failed ? now() : null,
        ])->save();

        return $failed ? 'failed' : 'retry';
    }

    private static function fail(Draft $draft, string $error): string
    {
        $draft->forceFill(['status' => 'failed', 'error' => mb_substr($error, 0, 255), 'next_at' => null, 'finished_at' => now()])->save();

        return 'failed';
    }
}
