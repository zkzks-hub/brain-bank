<?php

namespace App\Knowledge;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Access\Permissions;
use App\Models\ActivityEntry;
use App\Models\Addition;
use App\Models\AdditionStatement;
use App\Models\AskedQuestion;
use App\Models\Card;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Membership;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Add (system plan B5, switch R2; architecture doc section 7, step 6;
 * docs/KNOWLEDGE.md "Review app, part 2"): a person of the company writes
 * what they know about a product family in plain words. AI (task
 * split_added_text, the person's own AI settings, plan 8.7) splits it into
 * statements; each one is checked in code against the text before the person
 * sees it:
 *
 * - its quote must be in the text (QuoteCheck, the same normalising as for
 *   sources): the person's text is the source of what they added;
 * - every figure of the statement must be in its quote (or the product's
 *   name and code), and most of its words too, so the split cannot add;
 * - pricing, a customer's settings and system designs are not collected
 *   (architecture doc section 8, "Not collected").
 *
 * The person keeps the statements that say what they meant and sends them
 * for review: each becomes a card of kind "added", routed by topic like the
 * others, but never to its own author (four eyes on what goes in).
 *
 * Splitting runs in the background (SplitAddedText), one text per step, so no
 * web request waits for AI.
 */
final class Adding
{
    public const TEXT_MIN = 20;

    public const TEXT_MAX = 4000;

    /** Statements kept from one text at most. */
    public const MAX_STATEMENTS = 12;

    /** Texts a person may have open at once (not sent or discarded yet). */
    public const OPEN_MAX = 5;

    /** Texts a person may add in a day (AI cost and noise). */
    public const DAY_MAX = 30;

    /** Seconds the split may take, retries and fallback included (one job step). */
    public const AI_BUDGET = 38;

    public const JOB_TIMEOUT = 50;

    /** Seconds in which a job starts new texts (see Drafter::WINDOW). */
    public const WINDOW = 5;

    public static int $window = self::WINDOW;

    /** Share of a statement's own words that its quote must hold. */
    public const WORD_SHARE = 0.5;

    public const REASONS = [
        'empty' => 'Empty statement',
        'quote_short' => 'Quotes too little of your text',
        'quote_missing' => 'Its words are not in your text',
        'number_missing' => 'Has a figure your words do not have',
        'words_missing' => 'Says more than your words',
        'not_collected' => 'Pricing, a customer\'s settings or a system design: not collected',
        'repeat' => 'Says the same as another statement',
        'extra' => 'More statements than one text takes',
    ];

    /** Who adds knowledge: active people of the company with R2. Not the Super Admin: what is added must come from the company's own people. */
    public static function canAdd(User $user, ?Tenant $company): bool
    {
        return $company !== null && (bool) $user->membershipIn($company)?->allows('R2');
    }

    /**
     * The products of a family's current export, for the form and the check.
     *
     * @return \Illuminate\Support\Collection<int, CatalogItem> by site_id
     */
    public static function products(CatalogFamily $family)
    {
        if (! $family->current_export_id) {
            return collect();
        }

        return CatalogItem::query()->where('tenant_id', $family->tenant_id)->where('catalog_export_id', $family->current_export_id)
            ->orderBy('title')->orderBy('site_id')->limit(Drafter::MAX_PRODUCTS * 5)->get(['site_id', 'sku', 'title'])->keyBy('site_id');
    }

    /**
     * Keep a person's text and start the split.
     *
     * @throws ValidationException
     */
    public static function create(User $user, Tenant $company, CatalogFamily $family, ?int $siteId, ?string $question, string $text,
        ?AskedQuestion $asked = null): Addition
    {
        $membership = $user->membershipIn($company);
        if (! $membership?->allows('R2') || $family->tenant_id !== $company->id) {
            self::fail('text', 'You cannot add knowledge in '.$company->name.'.');
        }
        $text = self::clean($text);
        if (mb_strlen($text) < self::TEXT_MIN) {
            self::fail('text', 'Write at least a sentence: what you know, in your own words.');
        }
        if (mb_strlen($text) > self::TEXT_MAX) {
            self::fail('text', 'The text can have at most '.number_format(self::TEXT_MAX).' characters. Send the rest as a second text.');
        }
        if ($question !== null && ! Questions::exists($question)) {
            self::fail('question', 'Choose one of the family questions, or "Anything about the family".');
        }
        if (! $family->current_export_id) {
            self::fail('text', 'This family has no products yet. Add knowledge once the site has sent it.');
        }
        if ($siteId !== null && ! self::products($family)->has($siteId)) {
            self::fail('product', 'Choose a product of '.$family->name.', or the whole family.');
        }
        // An answer to a question a colleague sent from Ask (docs/ASK.md): that question, not a family question.
        if ($asked !== null && ($asked->tenant_id !== $company->id || $asked->catalog_family_id !== $family->id || $asked->withdrawn())) {
            self::fail('text', 'That question is no longer waiting for an answer in '.$family->name.'.');
        }
        if ($asked !== null) {
            $question = null;
        }

        $addition = DB::transaction(function () use ($user, $company, $family, $siteId, $question, $text, $asked) {
            // One person's texts at a time, so two quick presses cannot pass the limits together.
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $mine = Addition::query()->where('tenant_id', $company->id)->where('user_id', $user->id);
            if ((clone $mine)->whereNotIn('status', ['sent', 'discarded'])->count() >= self::OPEN_MAX) {
                self::fail('text', 'You have '.self::OPEN_MAX.' texts that are not sent yet. Send or discard one of them first (Add, "Your texts").');
            }
            if ((clone $mine)->where('created_at', '>=', now()->subDay())->count() >= self::DAY_MAX) {
                self::fail('text', 'You added '.self::DAY_MAX.' texts in the last 24 hours, the most for a day. Try again tomorrow.');
            }
            $addition = Addition::query()->create([
                'tenant_id' => $company->id, 'user_id' => $user->id, 'catalog_family_id' => $family->id, 'site_id' => $siteId,
                'question' => $question, 'asked_question_id' => $asked?->id, 'text' => $text, 'status' => 'queued', 'prompt_version' => Tasks::get('split_added_text')['version'],
            ]);
            ActivityEntry::record('knowledge.text_added', $company, $addition, after: [
                'family' => $family->name, 'characters' => mb_strlen($text),
            ] + ($question ? ['question' => Questions::text($question)] : []) + ($asked ? ['answers' => mb_substr($asked->question, 0, 200)] : []), actor: $user);
            \App\Work\Tasks::answered($company, $user, $family, $question, $asked);

            return $addition;
        });
        self::dispatch($company->id);

        return $addition;
    }

    /** What the text answers, for the split: a family question, a question a colleague asked, or anything about the family. */
    private static function questionInput(Addition $addition): string
    {
        if ($addition->question) {
            return Questions::text($addition->question).' ('.Questions::hint($addition->question).')';
        }
        $asked = $addition->asked_question_id
            ? AskedQuestion::query()->where('tenant_id', $addition->tenant_id)->whereKey($addition->asked_question_id)->value('question') : null;

        return $asked ? 'A colleague asked: '.$asked : 'Anything about the family';
    }

    /** Start the background split of a company's waiting texts. */
    public static function dispatch(int $tenant): void
    {
        \App\Jobs\SplitAddedText::dispatch($tenant);
    }

    /** Split texts of a company for WINDOW seconds. True when more is due. */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('adding:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $addition = self::next($tenant);
                if (! $addition) {
                    return false;
                }
                self::step($addition);
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::next($tenant) !== null;
        } finally {
            $lock->release();
        }
    }

    public static function next(int $tenant): ?Addition
    {
        return Addition::query()->where('tenant_id', $tenant)->whereIn('status', Addition::BUSY)
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderBy('id')->first();
    }

    /**
     * Split one text.
     *
     * @return string ready, retry, failed or waiting
     */
    public static function step(Addition $addition): string
    {
        if ($addition->attempts >= Addition::ATTEMPTS) {
            return self::finish($addition, 'failed', 'It stopped '.Addition::ATTEMPTS.' times while it was being read.');
        }
        $addition->forceFill(['status' => 'running', 'attempts' => $addition->attempts + 1])->save();

        try {
            $membership = Membership::query()->where('tenant_id', $addition->tenant_id)->where('user_id', $addition->user_id)->first();
            if (! $membership?->allows('R2')) {
                return self::finish($addition, 'failed', 'You can no longer add knowledge in this company.');
            }
            $family = CatalogFamily::query()->where('tenant_id', $addition->tenant_id)->find($addition->catalog_family_id);
            if (! $family || ! $family->current_export_id) {
                return self::finish($addition, 'failed', 'The family or its products are gone.');
            }
            $products = self::products($family);
            $focus = $addition->site_id ? $products[$addition->site_id] ?? null : null;
            if ($addition->site_id && ! $focus) {
                return self::finish($addition, 'failed', 'The product is no longer in the family.');
            }

            $run = app(TaskRunner::class)->personal($membership, 'split_added_text', [
                'family' => $family->name,
                'about' => $focus ? self::cell(trim($focus->sku.' '.$focus->title)) : 'The whole family',
                'question' => self::questionInput($addition),
                'products' => self::productLines($products),
                'topics' => implode("\n", array_map(fn ($key, $label) => $key.' '.$label, array_keys(self::topics()), self::topics())),
                'text' => $addition->text,
            ], budget: self::AI_BUDGET);

            if (! $run->ok) {
                if ($run->paused || self::aiUnavailable($run)) {
                    $addition->forceFill(['status' => 'waiting', 'attempts' => 0, 'next_at' => null, 'error' => mb_substr((string) $run->error, 0, 255),
                        'cost' => (float) $addition->cost + $run->cost(), 'last_run' => $run->run])->save();

                    return 'waiting';
                }

                return self::retry($addition, (string) $run->error, $run->cost(), $run->run);
            }

            return self::save($addition, $products, $run);
        } catch (Throwable $e) {
            report($e);

            return self::retry($addition, 'Unexpected error while reading the text: '.mb_substr($e->getMessage(), 0, 150), 0.0, null);
        }
    }

    /** @param \Illuminate\Support\Collection<int, CatalogItem> $products */
    private static function save(Addition $addition, $products, TaskRun $run): string
    {
        $checked = self::check(is_array($run->data['statements'] ?? null) ? $run->data['statements'] : [], $addition->text, $products,
            $addition->site_id, $addition->question);
        $now = now();

        DB::transaction(function () use ($addition, $checked, $run, $now) {
            AdditionStatement::query()->where('tenant_id', $addition->tenant_id)->where('addition_id', $addition->id)->delete();
            $rows = [];
            foreach (array_merge($checked['kept'], $checked['dropped']) as $i => $s) {
                $rows[] = [
                    'tenant_id' => $addition->tenant_id, 'addition_id' => $addition->id, 'position' => $i + 1,
                    'statement' => $s['statement'], 'quote' => $s['quote'], 'topic' => $s['topic'], 'question' => $s['question'],
                    'site_id' => $s['site_id'], 'result' => $s['reason'] === null ? 'kept' : 'dropped', 'reason' => $s['reason'],
                    'keep' => $s['reason'] === null, 'created_at' => $now, 'updated_at' => $now,
                ];
            }
            if ($rows !== []) {
                AdditionStatement::query()->insert($rows);
            }
            $addition->forceFill([
                'status' => 'ready', 'found' => count($rows), 'kept' => count($checked['kept']), 'dropped' => count($checked['dropped']),
                'cost' => (float) $addition->cost + $run->cost(), 'last_run' => $run->run, 'attempts' => 0, 'next_at' => null, 'error' => null,
                'ready_at' => $now,
            ])->save();
        });

        return 'ready';
    }

    /**
     * The deterministic check of a split (no AI).
     *
     * @param  \Illuminate\Support\Collection<int, CatalogItem>  $products  the family's products by site_id
     * @return array{kept: list<array>, dropped: list<array>} each: statement, quote, topic, question, site_id, reason
     */
    public static function check(array $statements, string $text, $products, ?int $focus, ?string $question): array
    {
        $prepared = QuoteCheck::prepare($text);
        $codes = [];
        foreach ($products as $siteId => $item) {
            if (trim((string) $item->sku) !== '') {
                $codes[mb_strtolower(trim((string) $item->sku))] = (int) $siteId;
            }
        }
        $topics = array_keys(self::topics());
        $kept = [];
        $dropped = [];
        $seen = [];
        foreach (array_slice($statements, 0, 40) as $item) {
            $statement = mb_substr(self::clean((string) ($item['statement'] ?? ''), true), 0, 400);
            $quote = mb_substr(self::clean((string) ($item['quote'] ?? ''), true), 0, 600);
            $code = mb_strtolower(trim((string) ($item['product'] ?? '')));
            $siteId = $focus ?? ($codes[$code] ?? null);
            $topic = $question !== null ? Questions::topic($question)
                : (in_array($item['topic'] ?? null, $topics, true) ? $item['topic'] : 'T5');
            $names = $siteId !== null && isset($products[$siteId]) ? $products[$siteId]->sku.' '.$products[$siteId]->title : '';
            $found = $quote === '' ? 'quote_short' : QuoteCheck::find($prepared, $quote);

            $reason = match (true) {
                $statement === '' => 'empty',
                ($item['class'] ?? 'fact') !== 'fact' => 'not_collected',
                $found !== null => $found,
                ! self::figuresHeld($statement, $quote.' '.$names) => 'number_missing',
                ! self::wordsHeld($statement, $quote.' '.$names) => 'words_missing',
                isset($seen[self::plain($statement)]) => 'repeat',
                count($kept) >= self::MAX_STATEMENTS => 'extra',
                default => null,
            };
            $row = ['statement' => $statement === '' ? '(empty)' : $statement, 'quote' => $quote === '' ? null : $quote, 'topic' => $topic,
                'question' => $question, 'site_id' => $siteId, 'reason' => $reason];
            if ($reason !== null) {
                $dropped[] = $row;

                continue;
            }
            $seen[self::plain($statement)] = true;
            $kept[] = $row;
        }

        return ['kept' => $kept, 'dropped' => $dropped];
    }

    /**
     * Send the statements the person kept for review: each becomes a card.
     *
     * @param  list<int>  $keep  addition_statements ids the person ticked
     * @return int the cards made
     *
     * @throws ValidationException
     */
    public static function send(Addition $addition, User $user, Tenant $company, array $keep): int
    {
        return DB::transaction(function () use ($addition, $user, $company, $keep) {
            $addition = Addition::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($addition->id)->lockForUpdate()->firstOrFail();
            if ($addition->status !== 'ready') {
                self::fail('keep', $addition->status === 'sent' ? 'This text was sent already.' : 'This text is not ready to send.');
            }
            if (! self::canAdd($user, $company)) {
                self::fail('keep', 'You can no longer add knowledge in '.$company->name.'.');
            }
            $statements = AdditionStatement::query()->where('tenant_id', $company->id)->where('addition_id', $addition->id)
                ->where('result', 'kept')->orderBy('position')->get();
            $keep = array_map('intval', $keep);
            $chosen = $statements->filter(fn ($s) => in_array($s->id, $keep, true));
            if ($chosen->isEmpty()) {
                self::fail('keep', 'Tick at least one statement to send, or discard the text.');
            }
            $now = now();
            foreach ($statements as $s) {
                $card = null;
                if ($chosen->contains('id', $s->id)) {
                    $card = Card::query()->forceCreate([
                        'tenant_id' => $company->id, 'catalog_family_id' => $addition->catalog_family_id,
                        'card_key' => hash('sha256', 'added:'.$addition->id.':'.$s->position), 'kind' => 'added', 'topic' => $s->topic ?? 'T5',
                        'lane' => 3, 'site_id' => $s->site_id, 'question' => $s->question, 'statement' => $s->statement, 'status' => 'open',
                        'addition_id' => $addition->id, 'added_by' => $user->id,
                        'signature' => hash('sha256', $s->statement.'|'.$s->quote), 'opened_at' => $now,
                    ]);
                }
                $s->forceFill(['keep' => $card !== null, 'card_id' => $card?->id])->save();
            }
            $addition->forceFill(['status' => 'sent', 'sent' => $chosen->count(), 'sent_at' => $now])->save();
            ActivityEntry::record('knowledge.text_sent', $company, $addition, after: [
                'family' => CatalogFamily::query()->whereKey($addition->catalog_family_id)->value('name'), 'cards' => $chosen->count(),
            ], actor: $user);

            return $chosen->count();
        });
    }

    /** Put a text aside: nothing of it goes for review. */
    public static function discard(Addition $addition, User $user, Tenant $company): bool
    {
        return DB::transaction(function () use ($addition, $user, $company) {
            $addition = Addition::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($addition->id)->lockForUpdate()->firstOrFail();
            if (! in_array($addition->status, ['ready', 'failed', 'waiting'], true)) {
                return false;
            }
            $addition->forceFill(['status' => 'discarded'])->save();
            ActivityEntry::record('knowledge.text_discarded', $company, $addition, after: ['statements' => $addition->kept], actor: $user);

            return true;
        });
    }

    /** Read a text that failed or waited for AI again. */
    public static function again(Addition $addition, User $user, Tenant $company): bool
    {
        $done = DB::transaction(function () use ($addition, $user, $company) {
            $addition = Addition::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($addition->id)->lockForUpdate()->firstOrFail();
            if (! in_array($addition->status, ['failed', 'waiting'], true)) {
                return false;
            }
            $addition->forceFill(['status' => 'queued', 'attempts' => 0, 'next_at' => null, 'error' => null])->save();

            return true;
        });
        if ($done) {
            self::dispatch($company->id);
        }

        return $done;
    }

    /** @return array<string, string> T1 to T7 with their names */
    public static function topics(): array
    {
        return Permissions::GROUPS['topics'][2];
    }

    /** Line breaks kept (paragraphs), other white space collapsed, control characters out. */
    private static function clean(string $text, bool $oneLine = false): string
    {
        $text = (string) preg_replace('/[^\P{C}\n\t]+/u', '', str_replace("\r\n", "\n", $text));
        if ($oneLine) {
            return trim((string) preg_replace('/\s+/u', ' ', $text));
        }
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace('/ *\n */', "\n", $text);

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /** Every number of the statement is a number of its quote or of the product's name and code. */
    private static function figuresHeld(string $statement, string $held): bool
    {
        $have = QuoteCheck::numbers(QuoteCheck::normalize($held));
        foreach (QuoteCheck::numbers(QuoteCheck::normalize($statement)) as $number) {
            if (! in_array($number, $have, true)) {
                return false;
            }
        }

        return true;
    }

    /** Most of the statement's own words (four letters or more) are in its quote or the product's name. */
    private static function wordsHeld(string $statement, string $held): bool
    {
        $words = self::words($statement);
        if (count($words) < 3) {
            return true;
        }
        $have = array_flip(self::words($held));
        $in = count(array_filter($words, fn ($w) => isset($have[$w])));

        return $in / count($words) >= self::WORD_SHARE;
    }

    /** @return list<string> the words of four letters or more, plain, a final "s" or "es" out */
    private static function words(string $text): array
    {
        preg_match_all('/\p{L}{4,}/u', QuoteCheck::normalize($text), $m);

        return array_values(array_unique(array_map(fn ($w) => (string) preg_replace('/(?<=\p{L}{3})(es|s)$/u', '', $w), $m[0])));
    }

    private static function plain(string $statement): string
    {
        return mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $statement)));
    }

    /** @param \Illuminate\Support\Collection<int, CatalogItem> $products */
    private static function productLines($products): string
    {
        $lines = $products->take(Drafter::MAX_PRODUCTS)->map(fn ($i) => trim(self::cell((string) $i->sku).' '.self::cell((string) $i->title)))->values()->all();
        if ($products->count() > Drafter::MAX_PRODUCTS) {
            $lines[] = '(more products not listed)';
        }

        return implode("\n", $lines);
    }

    private static function cell(string $text): string
    {
        return trim(str_replace('|', '/', (string) preg_replace('/\s+/u', ' ', $text)));
    }

    private static function aiUnavailable(TaskRun $run): bool
    {
        return $run->capped || ($run->calls !== [] && collect($run->calls)->every(fn ($call) => $call->outcome === 'blocked'));
    }

    private static function retry(Addition $addition, string $error, float $cost, ?string $run): string
    {
        $failed = $addition->attempts >= Addition::ATTEMPTS;
        $addition->forceFill([
            'status' => $failed ? 'failed' : 'queued', 'error' => mb_substr($error, 0, 255), 'cost' => (float) $addition->cost + $cost,
            'last_run' => $run ?? $addition->last_run, 'next_at' => $failed ? null : now()->addMinutes(Addition::RETRY_MINUTES),
        ])->save();

        return $failed ? 'failed' : 'retry';
    }

    private static function finish(Addition $addition, string $status, string $error): string
    {
        $addition->forceFill(['status' => $status, 'error' => mb_substr($error, 0, 255), 'next_at' => null])->save();

        return $status;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
