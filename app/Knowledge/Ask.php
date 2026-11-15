<?php

namespace App\Knowledge;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\ActivityEntry;
use App\Models\AiChat;
use App\Models\AiChatMessage;
use App\Models\AskedQuestion;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\Gap;
use App\Models\Membership;
use App\Models\Setting;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Ask (S10 part 3, system plan 14.2 and B11, switch C1; docs/ASK.md): a
 * person's own conversation with the company's knowledge.
 *
 * Each question is answered the way Test answers (App\Knowledge\Testing), so
 * the two can never disagree about what the knowledge says:
 *
 * 1. The family, in code: the one the person chose; else the families whose
 *    product codes or name words the question has (at most MAX_FAMILIES); else
 *    the family of the conversation's last answer (a follow-up); else, when
 *    the company has only one, that one. When none can be told, the answer
 *    asks the person to choose, with no AI call and no cost.
 * 2. Retrieval in code (Testing::sources): checked specifications and answers
 *    found true, scored by the words of the question and of the one before it.
 * 3. One model call (task chat_answer, the person's own AI settings, plan
 *    8.7), with the last CONTEXT_TURNS questions and answers so a follow-up is
 *    understood. The conversation is never a source.
 * 4. The same check in code as Test (Testing::check): a sentence with no
 *    source it was given, or a figure its sources and the question do not
 *    have, is removed.
 *
 * When the knowledge has no answer the person can send the question to the
 * open board (an AskedQuestion: a gap of kind "asked", so a question task),
 * and, only when a CEO or the Super Admin allowed it for the company, ask for
 * a general answer (task chat_general), always shown as "Not from the
 * knowledge base".
 *
 * Privacy: a conversation is read by the person who has it only; not by the
 * CEO, not by the Super Admin. Questions and answers are never copied into the
 * activity log; a question sent to the board is, since the board shows it.
 * Answering runs in the background (AnswerAsk), one step per run.
 */
final class Ask
{
    public const QUESTION_MIN = 3;

    public const QUESTION_MAX = 500;

    /** Families one answer looks in at most. */
    public const MAX_FAMILIES = 2;

    /** Earlier questions and answers the model sees, to understand a follow-up. */
    public const CONTEXT_TURNS = 3;

    /** Characters of each earlier answer the model sees. */
    public const CONTEXT_CHARS = 1000;

    /** Questions a person may have waiting for an answer at once. */
    public const OPEN_MAX = 2;

    /** Answers a person may ask for in a day (AI cost). */
    public const DAY_MAX = 60;

    /** Questions a person may send to the open board in a day. */
    public const BOARD_DAY_MAX = 10;

    /** Questions shown on a conversation's page, newest kept. */
    public const TURNS_SHOWN = 40;

    /** Conversations listed on one page. */
    public const CHATS_SHOWN = 30;

    /** Product codes read from one question at most. */
    private const CODES_MAX = 20;

    /** Seconds the answer may take, retries and fallback included (one job step). */
    public const AI_BUDGET = 38;

    public const JOB_TIMEOUT = 50;

    /** Seconds in which a job starts new answers (see Drafter::WINDOW). */
    public const WINDOW = 5;

    public static int $window = self::WINDOW;

    // ------------------------------------------------------------------ who

    /** Who uses Ask: active people of the company with C1. Not the Super Admin: answers run on the person's own AI settings. */
    public static function canUse(User $user, ?Tenant $company): bool
    {
        return $company !== null && (bool) $user->membershipIn($company)?->allows('C1');
    }

    /** Who decides whether Ask may give general answers: the company's CEOs and the Super Admin. */
    public static function canSetGeneral(User $user, ?Tenant $company): bool
    {
        return $company !== null && $user->managesPeopleIn($company);
    }

    /** The company allows general answers (off unless a CEO or the Super Admin switched it on). */
    public static function generalAllowed(Tenant|int $company): bool
    {
        return (bool) Setting::get(self::generalKey($company), false);
    }

    public static function setGeneral(User $user, Tenant $company, bool $on): bool
    {
        if (! self::canSetGeneral($user, $company)) {
            self::fail('general', 'Only a CEO or the Super Admin decides this.');
        }
        if (self::generalAllowed($company) === $on) {
            return false;
        }
        DB::transaction(function () use ($user, $company, $on) {
            Setting::put(self::generalKey($company), $on);
            ActivityEntry::record('ask.general_changed', $company, $company, before: ['general_answers' => $on ? 'Off' : 'On'],
                after: ['general_answers' => $on ? 'On' : 'Off'], actor: $user);
        });

        return true;
    }

    // ------------------------------------------------------------------ asking

    /**
     * Ask a question: in a new conversation ($chat null) or in one of the
     * person's own. $familyId: the family the person chose, or null to let
     * Brain Bank tell it from the question.
     *
     * @throws ValidationException
     */
    public static function ask(User $user, Tenant $company, ?AiChat $chat, string $question, ?int $familyId): AiChatMessage
    {
        if (! self::canUse($user, $company)) {
            self::fail('question', 'You cannot use Ask in '.$company->name.'.');
        }
        if ($chat && ($chat->tenant_id !== $company->id || $chat->user_id !== $user->id)) {
            abort(404);
        }
        $question = self::clean($question);
        if (mb_strlen($question) < self::QUESTION_MIN) {
            self::fail('question', 'Write your question.');
        }
        if (mb_strlen($question) > self::QUESTION_MAX) {
            self::fail('question', 'A question can have at most '.self::QUESTION_MAX.' characters. Ask one thing at a time.');
        }
        if ($familyId !== null) {
            self::family($company, $familyId) ?? self::fail('family', 'Choose one of the families, or let Brain Bank find it.');
        }

        $message = DB::transaction(function () use ($user, $company, $chat, $question, $familyId) {
            self::limits($user, $company);
            $now = now();
            if ($chat) {
                $chat = AiChat::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($chat->id)->lockForUpdate()->firstOrFail();
            } else {
                $chat = AiChat::query()->create([
                    'tenant_id' => $company->id, 'user_id' => $user->id, 'title' => self::title($question), 'last_at' => $now,
                ]);
            }
            $chat->forceFill(['turns' => $chat->turns + 1, 'last_at' => $now])->save();

            return AiChatMessage::query()->create([
                'tenant_id' => $company->id, 'ai_chat_id' => $chat->id, 'user_id' => $user->id, 'kind' => 'knowledge',
                'question' => $question, 'asked_family_id' => $familyId, 'status' => 'queued',
                'prompt_version' => Tasks::get('chat_answer')['version'],
            ]);
        });
        self::dispatch($company->id);

        return $message;
    }

    /**
     * A general answer to a question the knowledge did not answer, when the
     * company allows them. A new message of kind "general" in the same
     * conversation.
     *
     * @throws ValidationException
     */
    public static function general(AiChatMessage $message, User $user, Tenant $company): AiChatMessage
    {
        if (! self::canUse($user, $company)) {
            self::fail('general', 'You cannot use Ask in '.$company->name.'.');
        }
        if (! self::generalAllowed($company)) {
            self::fail('general', $company->name.' does not allow answers from outside the knowledge base.');
        }
        $general = DB::transaction(function () use ($message, $user, $company) {
            self::limits($user, $company);
            $message = AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($message->id)->lockForUpdate()->firstOrFail();
            if ($message->kind !== 'knowledge' || $message->status !== 'done' || $message->answered) {
                self::fail('general', 'A general answer is for a question the knowledge did not answer.');
            }
            if (AiChatMessage::query()->where('tenant_id', $company->id)->where('ai_chat_id', $message->ai_chat_id)->where('kind', 'general')
                ->where('id', '>', $message->id)->where('question', $message->question)->exists()) {
                self::fail('general', 'This question has a general answer already.');
            }
            $chat = AiChat::query()->where('tenant_id', $company->id)->whereKey($message->ai_chat_id)->lockForUpdate()->firstOrFail();
            $chat->forceFill(['turns' => $chat->turns + 1, 'last_at' => now()])->save();

            return AiChatMessage::query()->create([
                'tenant_id' => $company->id, 'ai_chat_id' => $chat->id, 'user_id' => $user->id, 'kind' => 'general',
                'question' => $message->question, 'status' => 'queued', 'prompt_version' => Tasks::get('chat_general')['version'],
            ]);
        });
        self::dispatch($company->id);

        return $general;
    }

    /** Answer a question that failed or waited for AI again (the person who asked it). */
    public static function retry(AiChatMessage $message, User $user, Tenant $company): bool
    {
        $done = DB::transaction(function () use ($message, $user, $company) {
            $message = AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($message->id)->lockForUpdate()->firstOrFail();
            if (! in_array($message->status, ['failed', 'waiting'], true) || ! self::canUse($user, $company)) {
                return false;
            }
            $message->forceFill(['status' => 'queued', 'attempts' => 0, 'next_at' => null, 'error' => null])->save();

            return true;
        });
        if ($done) {
            self::dispatch($company->id);
        }

        return $done;
    }

    /** Delete one of the person's conversations. Questions sent to the open board stay there: they are the company's work now. */
    public static function remove(AiChat $chat, User $user, Tenant $company): void
    {
        DB::transaction(function () use ($chat, $user, $company) {
            $chat = AiChat::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($chat->id)->lockForUpdate()->firstOrFail();
            $ids = AiChatMessage::query()->where('tenant_id', $company->id)->where('ai_chat_id', $chat->id)->pluck('id');
            foreach ($ids->chunk(500) as $chunk) {
                AskedQuestion::query()->where('tenant_id', $company->id)->whereIn('ai_chat_message_id', $chunk)->update(['ai_chat_message_id' => null]);
            }
            AiChatMessage::query()->where('tenant_id', $company->id)->where('ai_chat_id', $chat->id)->delete();
            $chat->delete();
        });
    }

    // ------------------------------------------------------------------ the open board

    /**
     * Send a question the knowledge did not answer to the open board. Its
     * family: the one given, else the family of the answer. Who adds knowledge
     * in that family sees it, with the asker's name.
     *
     * @throws ValidationException
     */
    public static function sendToBoard(AiChatMessage $message, User $user, Tenant $company, ?int $familyId, ?int $siteId): AskedQuestion
    {
        if (! self::canUse($user, $company)) {
            self::fail('board', 'You cannot use Ask in '.$company->name.'.');
        }
        [$asked, $family] = DB::transaction(function () use ($message, $user, $company, $familyId, $siteId) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $message = AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->whereKey($message->id)->lockForUpdate()->firstOrFail();
            if ($message->kind !== 'knowledge' || $message->status !== 'done' || $message->answered) {
                self::fail('board', 'Only a question the knowledge did not answer goes to the open board.');
            }
            if ($message->asked_question_id) {
                self::fail('board', 'This question is on the open board already.');
            }
            $family = self::family($company, $familyId ?? $message->catalog_family_id)
                ?? self::fail('family', 'Choose the family the question is about.');
            if ($siteId !== null && ! Adding::products($family)->has($siteId)) {
                self::fail('product', 'Choose a product of '.$family->name.', or the whole family.');
            }
            if (AskedQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)->where('created_at', '>=', now()->subDay())->count() >= self::BOARD_DAY_MAX) {
                self::fail('board', 'You sent '.self::BOARD_DAY_MAX.' questions to the open board in the last 24 hours, the most for a day. Try again tomorrow.');
            }
            $asked = AskedQuestion::query()->create([
                'tenant_id' => $company->id, 'catalog_family_id' => $family->id, 'site_id' => $siteId,
                'question' => mb_substr($message->question, 0, self::QUESTION_MAX), 'asked_by' => $user->id, 'ai_chat_message_id' => $message->id,
            ]);
            $message->forceFill(['asked_question_id' => $asked->id])->save();
            ActivityEntry::record('ask.sent_to_board', $company, $asked, after: ['family' => $family->name, 'question' => $asked->question], actor: $user);

            return [$asked, $family];
        });
        Gaps::family($family);

        return $asked;
    }

    /** Take a question back from the open board (the person who sent it). Its task ends; nobody is credited. */
    public static function withdraw(AskedQuestion $asked, User $user, Tenant $company): bool
    {
        $family = DB::transaction(function () use ($asked, $user, $company) {
            $asked = AskedQuestion::query()->where('tenant_id', $company->id)->where('asked_by', $user->id)->whereKey($asked->id)->lockForUpdate()->firstOrFail();
            if ($asked->withdrawn() || self::boardState($asked) !== 'open') {
                return null;
            }
            $asked->forceFill(['withdrawn_at' => now()])->save();
            $family = CatalogFamily::query()->where('tenant_id', $company->id)->find($asked->catalog_family_id);
            ActivityEntry::record('ask.withdrawn', $company, $asked, after: ['family' => $family?->name, 'question' => $asked->question], actor: $user);

            return $family;
        });
        if ($family) {
            Gaps::family($family);
        }

        return $family !== null;
    }

    /**
     * Where a question sent to the board stands: open (waiting for an
     * answer), answered (a statement added for it was found true), dismissed
     * (marked as not a gap on the knowledge desk) or withdrawn.
     */
    public static function boardState(AskedQuestion $asked, ?Gap $gap = null): string
    {
        if ($asked->withdrawn()) {
            return 'withdrawn';
        }
        $gap ??= Gap::query()->where('tenant_id', $asked->tenant_id)->where('kind', 'asked')->where('asked_question_id', $asked->id)->first(['id', 'status']);

        return match ($gap?->status) {
            'closed' => 'answered',
            'dismissed' => 'dismissed',
            default => 'open',
        };
    }

    // ------------------------------------------------------------------ answering

    /** Start the background answers of a company's waiting questions. */
    public static function dispatch(int $tenant): void
    {
        \App\Jobs\AnswerAsk::dispatch($tenant);
    }

    /** Answer questions of a company for WINDOW seconds. True when more is due. */
    public static function work(int $tenant, ?int $window = null): bool
    {
        $lock = Cache::lock('ask:'.$tenant, self::JOB_TIMEOUT + 30);
        if (! $lock->get()) {
            return false;
        }
        try {
            $window ??= self::$window;
            $start = hrtime(true);
            do {
                $message = self::next($tenant);
                if (! $message) {
                    return false;
                }
                self::step($message);
            } while ((hrtime(true) - $start) / 1e9 < $window);

            return self::next($tenant) !== null;
        } finally {
            $lock->release();
        }
    }

    public static function next(int $tenant): ?AiChatMessage
    {
        return AiChatMessage::query()->where('tenant_id', $tenant)->whereIn('status', AiChatMessage::BUSY)
            ->where(fn ($q) => $q->whereNull('next_at')->orWhere('next_at', '<=', now()))
            ->orderBy('id')->first();
    }

    /**
     * Answer one question.
     *
     * @return string done, retry, failed or waiting
     */
    public static function step(AiChatMessage $message): string
    {
        if ($message->attempts >= AiChatMessage::ATTEMPTS) {
            return self::finish($message, 'failed', 'It stopped '.AiChatMessage::ATTEMPTS.' times while it was being answered.');
        }
        $message->forceFill(['status' => 'running', 'attempts' => $message->attempts + 1])->save();

        try {
            $membership = Membership::query()->where('tenant_id', $message->tenant_id)->where('user_id', $message->user_id)->first();
            if (! $membership?->allows('C1')) {
                return self::finish($message, 'failed', 'You can no longer use Ask in this company.');
            }
            $chat = AiChat::query()->where('tenant_id', $message->tenant_id)->find($message->ai_chat_id);
            if (! $chat) {
                return self::finish($message, 'failed', 'The conversation was deleted.');
            }

            return $message->kind === 'general'
                ? self::answerGeneral($message, $chat, $membership)
                : self::answerKnowledge($message, $chat, $membership);
        } catch (Throwable $e) {
            report($e);

            return self::requeue($message, 'Unexpected error while answering: '.mb_substr($e->getMessage(), 0, 150), 0.0, null);
        }
    }

    private static function answerKnowledge(AiChatMessage $message, AiChat $chat, Membership $membership): string
    {
        $tenant = (int) $message->tenant_id;
        $previous = self::previous($message);
        $families = self::families($tenant, $message, $chat, $previous);
        if ($families->isEmpty()) {
            // No family can be told: ask the person to choose one. No AI call, no cost.
            return self::save($message, $chat, null, [], ['answered' => false, 'sentences' => [], 'missing' => null], null, needsFamily: true);
        }
        // The question, with the one before it: a follow-up ("and in the cold?") finds the same products.
        $lastQuestion = $previous->where('kind', 'knowledge')->last()?->question;
        $sources = self::sources($families, trim($message->question.' '.($lastQuestion ?? '')));
        if ($sources === []) {
            return self::save($message, $chat, $families->first(), [], ['answered' => false, 'sentences' => [],
                'missing' => 'Nobody has checked a specification or an answer of '.$families->pluck('name')->implode(' or ').' that fits this question yet.'], null);
        }

        $result = app(TaskRunner::class)->personal($membership, 'chat_answer', [
            'families' => $families->pluck('name')->implode(', '),
            'conversation' => self::conversation($previous),
            'question' => $message->question,
            'sources' => array_map(fn (array $s) => ['id' => $s['ref'], 'kind' => $s['type'] === 'spec' ? 'specification' : 'answer']
                + ($families->count() > 1 ? ['family' => $s['family']] : []) + ['text' => $s['text']], $sources),
        ], budget: self::AI_BUDGET);

        if (! $result->ok) {
            return self::stopped($message, $result);
        }

        return self::save($message, $chat, $families->first(), $sources, $result->data, $result);
    }

    private static function answerGeneral(AiChatMessage $message, AiChat $chat, Membership $membership): string
    {
        if (! self::generalAllowed((int) $message->tenant_id)) {
            return self::finish($message, 'failed', 'Answers from outside the knowledge base were switched off for this company.');
        }
        // Only the earlier questions: nothing of the knowledge goes into a general answer.
        $result = app(TaskRunner::class)->personal($membership, 'chat_general', [
            'conversation' => self::previous($message)->map(fn (AiChatMessage $m) => ['question' => $m->question])->values()->all(),
            'question' => $message->question,
        ], budget: self::AI_BUDGET);
        if (! $result->ok) {
            return self::stopped($message, $result);
        }
        $paragraphs = [];
        foreach (array_slice(is_array($result->data['paragraphs'] ?? null) ? $result->data['paragraphs'] : [], 0, 8) as $text) {
            $text = mb_substr(self::clean(is_string($text) ? $text : ''), 0, 1200);
            if ($text !== '') {
                $paragraphs[] = ['text' => $text, 'sources' => []];
            }
        }
        $message->forceFill([
            'status' => 'done', 'answered' => $paragraphs !== [], 'sentences' => $paragraphs, 'removed' => [], 'sources' => [],
            'missing' => $paragraphs === [] ? 'No general answer came back.' : null,
            'cost' => (float) $message->cost + $result->cost(), 'last_run' => $result->run,
            'attempts' => 0, 'next_at' => null, 'error' => null, 'done_at' => now(),
        ])->save();

        return 'done';
    }

    /**
     * The families to look in, best first (no AI): the person's choice; else
     * those whose product codes or name words the question has; else the
     * family of the conversation's last answer; else the company's only one.
     *
     * @param  Collection<int, AiChatMessage>  $previous
     * @return Collection<int, CatalogFamily>
     */
    public static function families(int $tenant, AiChatMessage $message, AiChat $chat, Collection $previous): Collection
    {
        $all = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('current_export_id')->orderBy('id')
            ->get(['id', 'tenant_id', 'name', 'slug', 'current_export_id']);
        if ($message->asked_family_id) {
            return $all->where('id', $message->asked_family_id)->values();
        }
        $found = self::detect($all, $message->question);
        if ($found->isEmpty()) {
            $last = $previous->where('kind', 'knowledge')->whereNotNull('catalog_family_id')->last()?->catalog_family_id ?? $chat->catalog_family_id;
            $found = $all->where('id', $last)->values();
        }
        if ($found->isEmpty() && $all->count() === 1) {
            $found = $all;
        }

        return $found;
    }

    /**
     * Families a question is about, from the product codes and the words of
     * their names it has. Two queries at most.
     *
     * @param  Collection<int, CatalogFamily>  $all
     * @return Collection<int, CatalogFamily>
     */
    public static function detect(Collection $all, string $question): Collection
    {
        if ($all->isEmpty()) {
            return collect();
        }
        $score = [];
        // Product codes: words with a digit, as the site writes them (the database compares them without case).
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-\.\/]*[\p{L}\p{N}]/u', $question, $m);
        $codes = array_slice(array_values(array_unique(array_filter($m[0], fn (string $w) => preg_match('/\d/', $w) && mb_strlen($w) >= 3 && mb_strlen($w) <= 64))), 0, self::CODES_MAX);
        if ($codes !== []) {
            $byExport = $all->pluck('id', 'current_export_id');
            $hits = CatalogItem::query()->where('tenant_id', $all->first()->tenant_id)->whereIn('catalog_export_id', $byExport->keys())
                ->whereIn('sku', $codes)->toBase()->selectRaw('catalog_export_id, count(*) as n')->groupBy('catalog_export_id')->pluck('n', 'catalog_export_id');
            foreach ($hits as $export => $n) {
                $id = (int) $byExport[$export];
                $score[$id] = ($score[$id] ?? 0) + 10 * (int) $n;
            }
        }
        $words = Testing::tokens($question);
        if ($words !== []) {
            foreach ($all as $family) {
                $hit = count(array_intersect($words, Testing::tokens($family->name)));
                if ($hit > 0) {
                    $score[$family->id] = ($score[$family->id] ?? 0) + 2 * $hit;
                }
            }
        }
        if ($score === []) {
            return collect();
        }
        arsort($score);
        $best = reset($score);
        // The best family, and the next ones only when they match nearly as well.
        $ids = array_slice(array_keys(array_filter($score, fn (int $s) => $s * 2 >= $best)), 0, self::MAX_FAMILIES);

        return collect($ids)->map(fn (int $id) => $all->firstWhere('id', $id))->filter()->values();
    }

    /**
     * What the answer may rest on, from each family (Testing::sources), with
     * one numbering across them.
     *
     * @param  Collection<int, CatalogFamily>  $families
     * @return list<array{ref: string, type: string, id: int, site_id: ?int, label: string, text: string, public: bool, family: string, family_id: int}>
     */
    public static function sources(Collection $families, string $question): array
    {
        $out = [];
        foreach ($families as $family) {
            foreach (Testing::sources($family, $question, null) as $row) {
                $out[] = ['ref' => 's'.(count($out) + 1)] + $row + ['family' => $family->name, 'family_id' => $family->id];
            }
        }

        return $out;
    }

    /**
     * The conversation's earlier questions and answers before $message,
     * oldest first (at most CONTEXT_TURNS answered ones).
     *
     * @return Collection<int, AiChatMessage>
     */
    private static function previous(AiChatMessage $message): Collection
    {
        return AiChatMessage::query()->where('tenant_id', $message->tenant_id)->where('ai_chat_id', $message->ai_chat_id)
            ->where('id', '<', $message->id)->where('status', 'done')->orderByDesc('id')->limit(self::CONTEXT_TURNS)
            ->get(['id', 'kind', 'question', 'sentences', 'catalog_family_id', 'answered'])->reverse()->values();
    }

    /**
     * @param  Collection<int, AiChatMessage>  $previous
     * @return list<array{question: string, answer: string}>
     */
    private static function conversation(Collection $previous): array
    {
        return $previous->map(function (AiChatMessage $m) {
            $answer = collect($m->sentences ?? [])->pluck('text')->implode(' ');
            $answer = $answer === '' ? '(The knowledge had no answer.)' : mb_substr($answer, 0, self::CONTEXT_CHARS);

            return ['question' => $m->question, 'answer' => ($m->kind === 'general' ? '(General answer, not from the knowledge base.) ' : '').$answer];
        })->values()->all();
    }

    /** @param list<array> $sources */
    private static function save(AiChatMessage $message, AiChat $chat, ?CatalogFamily $family, array $sources, ?array $data, ?TaskRun $result, bool $needsFamily = false): string
    {
        $checked = Testing::check(is_array($data['sentences'] ?? null) ? $data['sentences'] : [], $sources, $message->question);
        $answered = (bool) ($data['answered'] ?? false) && $checked['sentences'] !== [];
        $missing = trim(self::clean((string) ($data['missing'] ?? '')));
        if ((bool) ($data['answered'] ?? false) && $checked['sentences'] === []) {
            $missing = 'No sentence of the answer could be backed by what your colleagues checked.';
        }
        DB::transaction(function () use ($message, $chat, $family, $sources, $checked, $answered, $missing, $result, $needsFamily) {
            $message->forceFill([
                'status' => 'done', 'answered' => $answered, 'needs_family' => $needsFamily, 'catalog_family_id' => $family?->id,
                'sentences' => $checked['sentences'], 'removed' => $checked['removed'], 'sources' => $sources,
                'missing' => $missing === '' ? null : mb_substr($missing, 0, 500),
                'cost' => (float) $message->cost + ($result?->cost() ?? 0.0), 'last_run' => $result?->run ?? $message->last_run,
                'attempts' => 0, 'next_at' => null, 'error' => null, 'done_at' => now(),
            ])->save();
            if ($family) {
                AiChat::query()->where('tenant_id', $chat->tenant_id)->whereKey($chat->id)->update(['catalog_family_id' => $family->id]);
            }
        });

        return 'done';
    }

    /** The model could not answer: wait for AI (no model may take it, or a budget or cap is used), or try again shortly. */
    private static function stopped(AiChatMessage $message, TaskRun $result): string
    {
        if ($result->paused || $result->capped || ($result->calls !== [] && collect($result->calls)->every(fn ($call) => $call->outcome === 'blocked'))) {
            $message->forceFill(['status' => 'waiting', 'attempts' => 0, 'next_at' => null, 'error' => mb_substr((string) $result->error, 0, 255),
                'cost' => (float) $message->cost + $result->cost(), 'last_run' => $result->run])->save();

            return 'waiting';
        }

        return self::requeue($message, (string) $result->error, $result->cost(), $result->run);
    }

    // ------------------------------------------------------------------ reading

    /**
     * The person's conversations, latest first, before the conversation $before (keyset).
     *
     * @return Collection<int, AiChat>
     */
    public static function chats(User $user, Tenant $company, ?AiChat $before = null): Collection
    {
        return AiChat::query()->where('tenant_id', $company->id)->where('user_id', $user->id)
            ->when($before, fn ($q) => $q->where(fn ($w) => $w->where('last_at', '<', $before->last_at)
                ->orWhere(fn ($w) => $w->where('last_at', $before->last_at)->where('id', '<', $before->id))))
            ->orderByDesc('last_at')->orderByDesc('id')->limit(self::CHATS_SHOWN + 1)->get(['id', 'title', 'turns', 'last_at', 'catalog_family_id']);
    }

    /** Families a person can choose from: those with products. */
    public static function familyChoices(Tenant $company): Collection
    {
        return CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->orderBy('name')->get(['id', 'name']);
    }

    // ------------------------------------------------------------------ helpers

    public static function title(string $question): string
    {
        $question = self::clean($question);

        return mb_strlen($question) > 80 ? rtrim(mb_substr($question, 0, 79)).'…' : $question;
    }

    private static function family(Tenant $company, ?int $id): ?CatalogFamily
    {
        return $id ? CatalogFamily::query()->where('tenant_id', $company->id)->whereNotNull('current_export_id')->find($id) : null;
    }

    /** Busy and daily limits of a person, under a lock on their row (two quick presses cannot pass together). */
    private static function limits(User $user, Tenant $company): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first();
        $mine = AiChatMessage::query()->where('tenant_id', $company->id)->where('user_id', $user->id);
        if ((clone $mine)->whereIn('status', AiChatMessage::BUSY)->count() >= self::OPEN_MAX) {
            self::fail('question', 'You have '.self::OPEN_MAX.' questions being answered. Wait for one of them first.');
        }
        if ((clone $mine)->where('created_at', '>=', now()->subDay())->count() >= self::DAY_MAX) {
            self::fail('question', 'You asked '.self::DAY_MAX.' questions in the last 24 hours, the most for a day. Try again tomorrow.');
        }
    }

    private static function generalKey(Tenant|int $company): string
    {
        return 'ask.general.'.($company instanceof Tenant ? $company->id : $company);
    }

    /** Control characters out, one line. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text)));
    }

    private static function requeue(AiChatMessage $message, string $error, float $cost, ?string $aiRun): string
    {
        $failed = $message->attempts >= AiChatMessage::ATTEMPTS;
        $message->forceFill([
            'status' => $failed ? 'failed' : 'queued', 'error' => mb_substr($error, 0, 255), 'cost' => (float) $message->cost + $cost,
            'last_run' => $aiRun ?? $message->last_run, 'next_at' => $failed ? null : now()->addMinutes(AiChatMessage::RETRY_MINUTES),
        ])->save();

        return $failed ? 'failed' : 'retry';
    }

    private static function finish(AiChatMessage $message, string $status, string $error): string
    {
        $message->forceFill(['status' => $status, 'error' => mb_substr($error, 0, 255), 'next_at' => null])->save();

        return $status;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
