<?php

namespace App\Advisor;

use App\Ai\TaskRun;
use App\Ai\TaskRunner;
use App\Knowledge\QuoteCheck;
use App\Knowledge\Testing;
use App\Models\ActivityEntry;
use App\Models\AdvisorConversation;
use App\Models\AdvisorMessage;
use App\Models\AiModel;
use App\Models\Tenant;
use App\Publishing\PublicCopy;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The public advisor (system plan S11 and A14; architecture doc section 9;
 * docs/ADVISOR.md): answers a visitor's question on the company's website
 * from the public copy only, and says when a colleague should take over.
 *
 * The company's site relays every visitor request through its connector
 * (signed, docs/CONNECTOR.md); Brain Bank never answers a browser directly.
 *
 * One turn:
 *
 * 1. Limits: the advisor is on, the question's length, the visitor's rate,
 *    the conversation's turns, the company's questions and spend for the day.
 * 2. Retrieval in code from the public database only (Retrieval).
 * 3. One model call (task advisor_answer, system routing) that sees only
 *    those public facts. Structured: sentences with fact ids, product ids,
 *    a question back, what is missing, a handoff reason, the visitor's need.
 * 4. Checks in code: a sentence that names no given fact, or has a figure its
 *    facts and the question do not have, is removed; a product is shown only
 *    when it was given and a kept sentence cites a fact of it. When nothing
 *    is left the visitor gets the handoff message, never a guess.
 * 5. Handoff: a price, quote or stock question (told in code too), a design,
 *    integration, settings or compliance question, a request for a person,
 *    two turns in a row without an answer, an answer that failed its checks,
 *    or the advisor being unavailable.
 */
final class Advisor
{
    public const QUESTION_MIN = 2;

    public const QUESTION_MAX = 500;

    /** Seconds the model call may take, retries and fallback included; the site waits a little longer. */
    public const AI_BUDGET = 20;

    /** Earlier questions and answers the model sees as context (never as a source). */
    public const CONTEXT_TURNS = 3;

    /** Sentences of an answer shown at most. */
    public const MAX_SENTENCES = 6;

    /** Products shown with an answer at most. */
    public const MAX_PRODUCTS = 5;

    /** Products a conversation remembers (for the enquiry brief). */
    private const MAX_REMEMBERED = 20;

    /** Per visitor: questions a minute and an hour; conversations an hour. */
    public const VISITOR_MINUTE = 6;

    public const VISITOR_HOUR = 40;

    public const VISITOR_CONVERSATIONS_HOUR = 6;

    /** The first question comes at least this long after the conversation starts (a person reads the consent line first). */
    public const FIRST_QUESTION_SECONDS = 2;

    /** Turns in a row without an answer before the advisor hands over. */
    public const UNANSWERED_HANDOFF = 2;

    /** A turn still "being answered" after this long was cut off; the conversation goes on. */
    private const STUCK_SECONDS = 120;

    /** Conversations that became an enquiry are kept this long (the others: the company's retention days). */
    public const LEAD_DAYS = 730;

    /** Briefs a visitor may ask for an hour (each one reads the conversation). */
    public const BRIEFS_HOUR = 10;

    /** Characters of an enquiry brief at most (it goes into the site's own form). */
    public const BRIEF_MAX = 4000;

    /** Shown under every answer. */
    public const NOTE = 'Check the details with our team before you order.';

    /** reason => what the visitor reads. */
    public const HANDOFF = [
        'price' => 'Prices and quotes come from our team.',
        'quote' => 'Prices and quotes come from our team.',
        'stock' => 'Stock and delivery times come from our team.',
        'design' => 'Designing a system is work for our engineers.',
        'integration' => 'Integration questions are answered by our engineers.',
        'settings' => 'Settings and tuning are answered by our engineers.',
        'compliance' => 'Compliance and certification questions are answered by our team.',
        'person' => 'Our team can take it from here.',
        'unanswered' => 'Our team can answer this better than the product information here.',
        'unchecked' => 'I could not confirm that from the published product information, so our team should answer it.',
        'unavailable' => 'Answers are not available right now. Our team can help you instead.',
        'limit' => 'This conversation has reached its limit. Our team can take it from here.',
    ];

    /** reason => label on the back office screens. */
    public const HANDOFF_LABELS = [
        'price' => 'Price', 'quote' => 'Quote', 'stock' => 'Stock or delivery', 'design' => 'System design', 'integration' => 'Integration',
        'settings' => 'Settings', 'compliance' => 'Compliance', 'person' => 'Asked for a person', 'unanswered' => 'Two questions without an answer',
        'unchecked' => 'Answer failed the check', 'unavailable' => 'Answers unavailable', 'limit' => 'Conversation limit',
    ];

    /** Reasons the model may give (the schema's enum, "none" aside). */
    private const MODEL_REASONS = ['price', 'quote', 'stock', 'design', 'integration', 'settings', 'compliance', 'person'];

    public const NOT_COVERED = 'The published product information does not cover that yet.';

    public const NEED_FIELDS = ['industry' => 'Industry', 'application' => 'Application', 'surface' => 'Surface', 'environment' => 'Environment', 'range' => 'Reading range'];

    /** Told in code, before any model: what a colleague must answer whatever the model says. */
    private const PATTERNS = [
        'person' => '/\b(talk|speak|chat)\s+(to|with)\s+(a\s+|an\s+|your\s+|the\s+)?(real\s+)?(person|human|engineer|sales|rep|representative|someone|somebody|team|agent)\b|\b(call|email|contact)\s+me\b|\b(a\s+)?real\s+person\b/i',
        'quote' => '/\b(quote|quotation|rfq|proposal)s?\b/i',
        'price' => '/\b(price|prices|pricing|cost|costs|how much|discount|cheap|cheaper|cheapest|expensive|budget)\b|\$\s?\d/i',
        // Not "ship" or "shipping": shipping containers are what many visitors tag.
        'stock' => '/\b(in stock|stock|availability|lead time|lead-time|delivery time|delivery date)s?\b/i',
    ];

    /**
     * When the public copy has nothing for a question, these say in code that
     * it is work for the team (no model sees it then): a design, an
     * integration, settings, compliance. Only then: with facts found, the
     * model judges. Found with the test set's questions for the team (S11 part 3).
     */
    private const TEAM_PATTERNS = [
        'design' => '/\b(design|plan|lay\s?out|draw\s+up|architect)\w*\b[^.?!]{0,60}\b(system|setup|set-up|solution|installation|deployment|network|layout)s?\b|\bwhat\s+(should|do|would)\s+(we|i)\s+(need|buy|order)\b|\bbill\s+of\s+materials?\b|\bhow\s+many\s+(readers?|antennas?|tags?)\b/i',
        'integration' => '/\b(integrat\w*|api|sdk|erp|wms|sap|netsuite|oracle|middleware)\b/i',
        'settings' => '/\b(settings?|configur\w*|tun(e|ing)|power\s+levels?|antenna\s+placement)\b/i',
        'compliance' => '/\b(complian\w*|certif\w*|fda|fcc|ised|ce\s+mark\w*|audits?|regulat\w*|hipaa)\b/i',
    ];

    /** The keyed hash a visitor id is stored as: the site's id never leaves the request. */
    public static function visitor(int $tenant, string $id): string
    {
        return hash_hmac('sha256', $tenant.'|'.$id, (string) config('app.key'));
    }

    /**
     * Whether the advisor answers now on the company's site, and what about.
     *
     * retention_days and lead_days are for the consent line the site shows:
     * how long a conversation is kept, and how long one that became an enquiry.
     *
     * @return array{enabled: bool, available: bool, topics: list<string>, retention_days: int, lead_days: int}
     */
    public static function status(Tenant $company): array
    {
        $settings = Settings::for($company->id);
        $day = $settings['enabled'] ? self::today($company->id) : null;

        return [
            'enabled' => $settings['enabled'],
            'available' => $settings['enabled'] && self::dayLimit($settings, $day) === null,
            'topics' => $settings['enabled'] ? array_slice(Retrieval::allFamilies($company->id), 0, 8) : [],
            'retention_days' => (int) $settings['retention_days'],
            'lead_days' => self::LEAD_DAYS,
        ];
    }

    /**
     * A visitor opens the advisor and accepts the consent line.
     *
     * @return array the reply for the site: conversation handle, questions left, note, topics
     *
     * @throws Refused
     */
    public static function start(Tenant $company, string $visitorId, ?string $page): array
    {
        $settings = Settings::for($company->id);
        if (! $settings['enabled']) {
            throw new Refused('advisor_off', 403);
        }
        $visitor = self::visitor($company->id, $visitorId);
        self::hit('advisor:c:'.$company->id.':'.$visitor, self::VISITOR_CONVERSATIONS_HOUR, 3600);

        $conversation = PublicCopy::db()->transaction(function () use ($company, $settings, $visitor, $page) {
            $day = self::today($company->id, lock: true);
            if (self::dayLimit($settings, $day) !== null || (int) $day->conversations >= $settings['daily_turns']) {
                return null;
            }
            self::bump($company->id, ['conversations' => 1]);
            $now = now();

            return AdvisorConversation::query()->create([
                'tenant_id' => $company->id, 'public_id' => Str::random(32), 'visitor' => $visitor, 'page' => self::page($page),
                'turns' => 0, 'started_at' => $now, 'last_at' => $now,
            ]);
        });
        if ($conversation === null) {
            throw new Refused('limited', 429);
        }

        return [
            'conversation' => $conversation->public_id,
            'ref' => self::ref($conversation),
            'turns_left' => $settings['conversation_turns'],
            'note' => self::NOTE,
            'topics' => array_slice(Retrieval::allFamilies($company->id), 0, 8),
        ];
    }

    /** The visitor's conversation, or a refusal: not theirs, not this company's, or over. */
    public static function find(Tenant $company, string $handle, string $visitorId): AdvisorConversation
    {
        $conversation = preg_match('/^[A-Za-z0-9]{32}$/', $handle) ? AdvisorConversation::query()
            ->where('tenant_id', $company->id)->where('public_id', $handle)->first() : null;
        if (! $conversation || ! hash_equals($conversation->visitor, self::visitor($company->id, $visitorId))) {
            throw new Refused('not_found', 404);
        }

        return $conversation;
    }

    /**
     * The reference a colleague quotes: in the enquiry brief, in the site's
     * analytics events, and on the conversation screen ("Find a reference").
     * It names the conversation only; the handle stays the site's secret.
     */
    public static function ref(AdvisorConversation $conversation): string
    {
        return 'W-'.$conversation->id;
    }

    /** The conversation id in a reference, or null when it is not one. */
    public static function fromRef(string $ref): ?int
    {
        return preg_match('/^\s*W-?(\d{1,12})\s*$/i', $ref, $m) ? (int) $m[1] : null;
    }

    /**
     * The enquiry brief (architecture doc section 9, "Handoff"): what the
     * visitor needs, the products they were shown, their questions and the
     * page, as plain text the site puts into its own enquiry form, where the
     * visitor reads it, may change it and sends it with their contact
     * details. Brain Bank never sees those details.
     *
     * @return array{conversation: string, ref: string, brief: string}
     *
     * @throws Refused when the visitor asked for too many
     */
    public static function brief(AdvisorConversation $conversation): array
    {
        self::hit('advisor:b:'.$conversation->tenant_id.':'.$conversation->visitor, self::BRIEFS_HOUR, 3600);
        $ref = self::ref($conversation);
        $lines = ['Website chat '.$ref];
        if ($conversation->page) {
            $lines[] = 'Asked on: '.$conversation->page;
        }

        $need = (array) $conversation->need;
        $told = [];
        foreach (self::NEED_FIELDS as $field => $label) {
            if (! empty($need[$field]) && is_string($need[$field])) {
                $told[] = $label.': '.$need[$field];
            }
        }
        if ($told !== []) {
            array_push($lines, '', 'What they need', ...$told);
        }

        $shown = [];
        $questions = [];
        foreach (AdvisorMessage::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->orderBy('turn')->get(['turn', 'question', 'products', 'handoff_reason']) as $message) {
            foreach ((array) $message->products as $product) {
                $key = (string) ($product['site_id'] ?? $product['title'] ?? '');
                if ($key !== '' && ! isset($shown[$key]) && count($shown) < self::MAX_PRODUCTS * 2) {
                    $url = Retrieval::url($product['url'] ?? null);
                    $shown[$key] = trim((string) ($product['title'] ?? '').(! empty($product['code']) ? ' ('.$product['code'].')' : '')).($url ? ': '.$url : '');
                }
            }
            $questions[] = $message->question;
        }
        if ($shown !== []) {
            array_push($lines, '', 'Products they were shown', ...array_values($shown));
        }
        if ($questions !== []) {
            $lines[] = '';
            $lines[] = 'Their questions';
            foreach ($questions as $i => $question) {
                $lines[] = ($i + 1).'. '.$question;
            }
        }
        if ($conversation->handoff_reason) {
            array_push($lines, '', 'Passed to the team for: '.(self::HANDOFF_LABELS[$conversation->handoff_reason] ?? $conversation->handoff_reason));
        }

        $brief = implode("\n", $lines);
        if (mb_strlen($brief) > self::BRIEF_MAX) {
            $brief = rtrim(mb_substr($brief, 0, self::BRIEF_MAX - 1)).'…';
        }

        return ['conversation' => $conversation->public_id, 'ref' => $ref, 'brief' => $brief];
    }

    /**
     * The visitor sent the site's enquiry form with this conversation: it is
     * an enquiry now (kept LEAD_DAYS, counted on the Advisor screen). Saying
     * so again changes nothing.
     *
     * @return bool true the first time
     */
    public static function lead(AdvisorConversation $conversation): bool
    {
        $changed = AdvisorConversation::query()->whereKey($conversation->id)->whereNull('lead_at')->update(['lead_at' => now()]);
        $conversation->refresh();

        return $changed === 1;
    }

    /**
     * One visitor question: limits, retrieval, one model call, the checks,
     * the handoff. Never throws for the model's failure: the visitor gets the
     * handoff message.
     *
     * @throws Refused for a limit the site shows as such
     */
    public static function reply(Tenant $company, AdvisorConversation $conversation, string $question, ?string $page = null): array
    {
        $settings = Settings::for($company->id);
        if (! $settings['enabled']) {
            throw new Refused('advisor_off', 403);
        }
        if ($conversation->idle()) {
            throw new Refused('ended', 410);
        }
        $question = self::clean($question);
        $length = mb_strlen($question);
        if ($length < self::QUESTION_MIN || $length > self::QUESTION_MAX) {
            throw new Refused('question', 422);
        }
        if ($conversation->turns === 0 && $conversation->started_at->gt(now()->subSeconds(self::FIRST_QUESTION_SECONDS))) {
            throw new Refused('too_fast', 429, self::FIRST_QUESTION_SECONDS);
        }
        $key = 'advisor:q:'.$company->id.':'.$conversation->visitor;
        self::hit($key.':m', self::VISITOR_MINUTE, 60);
        self::hit($key.':h', self::VISITOR_HOUR, 3600);

        [$message, $limit] = self::reserve($company, $conversation, $settings, $question);
        if ($message === null) {
            return self::limited($conversation, $settings, $limit);
        }

        $started = hrtime(true);
        try {
            self::answer($company, $conversation, $message, $question);
        } catch (Throwable $e) {
            report($e);
            $message->forceFill(['status' => 'failed', 'error' => 'The answer stopped part way.', 'handoff_reason' => 'unavailable', 'done_at' => now()])->save();
            self::afterTurn($company, $conversation, $message, [], 0.0);
        }
        $message->forceFill(['ms' => (int) ((hrtime(true) - $started) / 1e6)])->save();

        return self::payload($conversation->refresh(), $message, $settings);
    }

    /** The visitor's rating of one answer (helpful or not), or null to take it back. */
    public static function rate(AdvisorConversation $conversation, int $turn, ?string $rating): bool
    {
        $message = AdvisorMessage::query()->where('tenant_id', $conversation->tenant_id)->where('conversation_id', $conversation->id)
            ->where('turn', $turn)->where('status', '!=', 'running')->first();
        if (! $message || ($rating !== null && ! array_key_exists($rating, AdvisorMessage::RATINGS))) {
            return false;
        }
        $message->forceFill(['rating' => $rating, 'rated_at' => $rating === null ? null : now()])->save();

        return true;
    }

    /**
     * Take the turn under the conversation's and the day's locks, so two
     * quick questions cannot pass a limit together.
     *
     * @return array{0: ?AdvisorMessage, 1: ?string} the message being answered, or the limit that stopped it
     */
    private static function reserve(Tenant $company, AdvisorConversation $conversation, array $settings, string $question): array
    {
        $limit = null;
        $message = PublicCopy::db()->transaction(function () use ($company, $conversation, $settings, $question, &$limit) {
            $locked = AdvisorConversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $running = AdvisorMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $locked->id)->where('status', 'running')->first();
            if ($running && $running->created_at->gt(now()->subSeconds(self::STUCK_SECONDS))) {
                throw new Refused('busy', 409, 5);
            }
            $running?->forceFill(['status' => 'failed', 'error' => 'The answer was cut off.', 'done_at' => now()])->save();

            if ($locked->turns >= $settings['conversation_turns']) {
                $limit = 'conversation';

                return null;
            }
            $day = self::today($company->id, lock: true);
            $limit = self::dayLimit($settings, $day);
            if ($limit !== null) {
                return null;
            }
            self::bump($company->id, ['turns' => 1]);
            $now = now();
            $locked->forceFill(['turns' => $locked->turns + 1, 'last_at' => $now])->save();

            return AdvisorMessage::query()->create([
                'tenant_id' => $company->id, 'conversation_id' => $locked->id, 'turn' => $locked->turns,
                'question' => $question, 'status' => 'running', 'created_at' => $now,
            ]);
        });
        if ($limit !== null && $limit !== 'conversation') {
            self::logCap($company, $settings, $limit);
        }
        $conversation->refresh();

        return [$message, $limit];
    }

    /** Steps 2 to 5 of a turn, written to the message and the conversation. */
    private static function answer(Tenant $company, AdvisorConversation $conversation, AdvisorMessage $message, string $question): void
    {
        $earlier = AdvisorMessage::query()->where('tenant_id', $company->id)->where('conversation_id', $conversation->id)
            ->where('turn', '<', $message->turn)->orderByDesc('turn')->limit(self::CONTEXT_TURNS)->get(['turn', 'question', 'answer', 'status'])
            ->reverse()->values()
            ->map(fn (AdvisorMessage $m) => ['question' => (string) $m->question,
                'answer' => implode(' ', array_map(fn ($s) => (string) ($s['text'] ?? ''), (array) $m->answer))])->all();

        $turn = self::compose($company, $question, $earlier, array_values(array_filter((array) $conversation->families, 'is_string')));
        $message->forceFill(array_intersect_key($turn, array_flip(self::MESSAGE_FIELDS)) + ['done_at' => now()])->save();
        self::afterTurn($company, $conversation, $message, $turn['families'], $turn['cost'], $turn['need'],
            array_map(fn (array $p) => $p['site_id'], $turn['products']));
    }

    /** What compose() returns that a message stores. */
    private const MESSAGE_FIELDS = ['status', 'answer', 'sources', 'products', 'removed', 'clarify', 'missing', 'handoff_reason', 'error', 'cost', 'ai_run'];

    /**
     * Steps 2 to 5 of one turn, stored nowhere: a person asked for, the
     * retrieval from the public copy, the model call, the checks in code and
     * the handoff reason. The website (answer()) and the test set
     * (TestRuns) both use it, so a test run measures exactly what visitors get.
     *
     * @param  list<array{question: string, answer: string}>  $earlier  the conversation's last turns (context, never a source)
     * @param  list<string>  $lastFamilies  the families of the conversation so far
     * @param  ?AiModel  $model  a test run: this model only, with $effort, instead of the routing
     * @return array{status: string, answer: list<array>, sources: list<array>, products: list<array>, removed: list<array>, clarify: ?string,
     *               missing: ?string, handoff_reason: ?string, error: ?string, cost: float, ai_run: ?string, families: list<string>,
     *               need: array, capped: bool}
     */
    public static function compose(Tenant $company, string $question, array $earlier = [], array $lastFamilies = [], ?AiModel $model = null, ?string $effort = null): array
    {
        $turn = ['status' => 'not_answered', 'answer' => [], 'sources' => [], 'products' => [], 'removed' => [], 'clarify' => null, 'missing' => null,
            'handoff_reason' => null, 'error' => null, 'cost' => 0.0, 'ai_run' => null, 'families' => [], 'need' => [], 'capped' => false];
        $told = self::told($question);
        if ($told === 'person') {
            return ['status' => 'handoff', 'handoff_reason' => 'person'] + $turn;
        }

        $families = Retrieval::families($company->id, $question) ?: $lastFamilies;
        $turn['families'] = $families;
        $last = $earlier === [] ? '' : (string) ($earlier[array_key_last($earlier)]['question'] ?? '');
        $found = Retrieval::sources($company->id, $families, $question, $last);

        if ($found['facts'] === []) {
            return ['missing' => self::NOT_COVERED, 'handoff_reason' => $told ?? self::forTeam($question)] + $turn;
        }

        $run = app(TaskRunner::class)->run('advisor_answer', [
            'company' => $company->name,
            'families' => $families !== [] ? $families : Retrieval::allFamilies($company->id),
            'conversation' => array_values($earlier),
            'question' => $question,
            'products' => array_map(fn (array $p) => array_filter(['id' => $p['ref'], 'title' => $p['title'], 'code' => $p['code']]), $found['products']),
            'facts' => array_map(fn (array $f) => ['id' => $f['ref'], 'product' => self::productRef($found['products'], $f['site_id']), 'text' => $f['text']], $found['facts']),
        ], $company, model: $model, effort: $effort, budget: self::AI_BUDGET);

        if (! $run->ok || ! is_array($run->data)) {
            return ['status' => 'failed', 'error' => mb_substr((string) $run->error, 0, 255), 'handoff_reason' => $told ?? 'unavailable',
                'cost' => $run->cost(), 'ai_run' => $run->run, 'capped' => $run->capped] + $turn;
        }

        return self::checked($question, $found, $run, $told) + $turn;
    }

    /** Step 4 and 5: the checks in code, then the turn as the visitor will see it. */
    private static function checked(string $question, array $found, TaskRun $run, ?string $told): array
    {
        $data = $run->data;
        $sentences = array_map(fn ($s) => is_array($s) ? ['text' => (string) ($s['text'] ?? ''), 'sources' => is_array($s['facts'] ?? null) ? $s['facts'] : []] : [],
            is_array($data['sentences'] ?? null) ? $data['sentences'] : []);
        $checked = Testing::check($sentences, $found['facts'], $question);
        $kept = array_slice($checked['sentences'], 0, self::MAX_SENTENCES);
        $removed = $checked['removed'];
        foreach (array_slice($checked['sentences'], self::MAX_SENTENCES) as $extra) {
            $removed[] = ['text' => $extra['text'], 'reason' => 'extra'];
        }

        // Number the cited facts in the order the answer cites them.
        $byRef = collect($found['facts'])->keyBy('ref');
        $numbers = [];
        $sources = [];
        $answer = [];
        foreach ($kept as $sentence) {
            $cited = [];
            foreach ($sentence['sources'] as $ref) {
                if (! isset($numbers[$ref])) {
                    $fact = $byRef[$ref];
                    $numbers[$ref] = count($numbers) + 1;
                    $sources[] = ['n' => $numbers[$ref], 'fact_id' => $fact['fact_id'], 'site_id' => $fact['site_id'], 'product' => $fact['product'],
                        'attribute' => $fact['attribute'], 'value' => $fact['value']];
                }
                $cited[] = $numbers[$ref];
            }
            $answer[] = ['text' => $sentence['text'], 'sources' => $cited];
        }

        // A product is shown only when the model was given it and a kept sentence cites one of its facts.
        $cited = array_values(array_unique(array_map(fn (array $s) => $s['site_id'], $sources)));
        $given = collect($found['products'])->keyBy('ref');
        $named = [];
        foreach (is_array($data['products'] ?? null) ? $data['products'] : [] as $ref) {
            $product = is_string($ref) ? $given[$ref] ?? null : null;
            if ($product === null) {
                $removed[] = ['text' => 'A product it was not given', 'reason' => 'product'];
            } elseif (in_array($product['site_id'], $cited, true)) {
                $named[$product['site_id']] = true;
            }
        }
        $order = array_values(array_unique(array_merge(array_keys($named), $cited)));
        $products = [];
        foreach (array_slice($order, 0, self::MAX_PRODUCTS) as $siteId) {
            $p = $given->firstWhere('site_id', $siteId);
            $products[] = ['site_id' => $siteId, 'title' => $p['title'], 'code' => $p['code'], 'url' => $p['url']];
        }

        $claimed = (bool) ($data['answered'] ?? false);
        $status = match (true) {
            $answer === [] => 'not_answered',
            $claimed => 'answered',
            default => 'partial',
        };
        $missing = $status === 'answered' ? null : self::freeText($data['missing'] ?? null, $question, false);
        $reason = $told ?? (in_array($data['handoff'] ?? null, self::MODEL_REASONS, true) ? $data['handoff'] : null);
        if ($claimed && $answer === []) {
            $missing = null;
            $reason ??= 'unchecked';
        }

        return [
            'status' => $status, 'answer' => $answer, 'sources' => $sources, 'products' => $products, 'removed' => $removed,
            'clarify' => $status === 'answered' ? null : self::freeText($data['clarify'] ?? null, $question, true),
            'missing' => $missing ?? ($status === 'not_answered' && $reason === null ? self::NOT_COVERED : null),
            'handoff_reason' => $reason, 'cost' => $run->cost(), 'ai_run' => $run->run,
            'need' => is_array($data['need'] ?? null) ? $data['need'] : [],
        ];
    }

    /** The conversation and the day after a turn: streak, handoff, need, products, spend. */
    private static function afterTurn(Tenant $company, AdvisorConversation $conversation, AdvisorMessage $message, array $families, float $cost,
        array $need = [], array $products = []): void
    {
        $unanswered = in_array($message->status, ['not_answered', 'failed'], true);
        PublicCopy::db()->transaction(function () use ($conversation, $message, $families, $cost, $need, $products, $unanswered) {
            $c = AdvisorConversation::query()->whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $streak = $unanswered ? $c->unanswered_streak + 1 : 0;
            if ($message->handoff_reason === null && $streak >= self::UNANSWERED_HANDOFF) {
                $message->forceFill(['handoff_reason' => 'unanswered'])->save();
            }
            $merged = (array) $c->need;
            foreach (self::NEED_FIELDS as $field => $label) {
                $value = isset($need[$field]) && is_string($need[$field]) ? mb_substr(self::clean($need[$field]), 0, 120) : '';
                if ($value !== '') {
                    $merged[$field] = $value;
                }
            }
            $c->forceFill([
                'unanswered_streak' => min($streak, 255),
                'families' => $families !== [] ? array_values($families) : $c->families,
                'need' => $merged === [] ? null : $merged,
                'products' => array_slice(array_values(array_unique(array_merge($products, (array) $c->products))), 0, self::MAX_REMEMBERED),
                'handoff_reason' => $message->handoff_reason ?? $c->handoff_reason,
                'handoff_at' => $c->handoff_at ?? ($message->handoff_reason !== null ? now() : null),
                'cost' => round((float) $c->cost + $cost, 6),
            ])->save();
        });
        if ($cost > 0) {
            self::bump($company->id, ['spend' => $cost]);
            $settings = Settings::for($company->id);
            if (self::dayLimit($settings, self::today($company->id)) === 'day_spend') {
                self::logCap($company, $settings, 'day_spend');
            }
        }
        $conversation->refresh();
    }

    /** What the site shows for one turn. */
    public static function payload(AdvisorConversation $conversation, AdvisorMessage $message, array $settings): array
    {
        $reason = $message->handoff_reason;
        $say = match ($message->status) {
            'answered' => null,
            'partial', 'not_answered' => $message->missing,
            default => null,
        };

        return [
            'conversation' => $conversation->public_id,
            'turn' => $message->turn,
            'status' => $message->status,
            'answer' => array_map(fn (array $s) => ['text' => (string) $s['text'], 'sources' => array_map('intval', (array) $s['sources'])], (array) $message->answer),
            'sources' => array_map(fn (array $s) => ['n' => (int) $s['n'], 'product' => (string) $s['product'], 'attribute' => (string) $s['attribute'], 'value' => (string) $s['value']],
                (array) $message->sources),
            'products' => array_map(fn (array $p) => ['title' => (string) $p['title'], 'code' => $p['code'], 'url' => $p['url']], (array) $message->products),
            'clarify' => $message->clarify,
            'say' => $say,
            'handoff' => ['offered' => $reason !== null, 'reason' => $reason, 'say' => $reason !== null ? self::HANDOFF[$reason] ?? self::HANDOFF['person'] : null],
            'note' => (array) $message->answer !== [] ? self::NOTE : null,
            'turns_left' => max(0, $settings['conversation_turns'] - $conversation->turns),
        ];
    }

    /** A turn a limit stopped: nothing is stored and the visitor is offered a colleague. */
    private static function limited(AdvisorConversation $conversation, array $settings, ?string $limit): array
    {
        return [
            'conversation' => $conversation->public_id, 'turn' => null, 'status' => 'limited', 'limit' => $limit,
            'answer' => [], 'sources' => [], 'products' => [], 'clarify' => null,
            'say' => $limit === 'conversation' ? null : self::HANDOFF['unavailable'],
            'handoff' => ['offered' => true, 'reason' => $limit === 'conversation' ? 'limit' : 'unavailable',
                'say' => $limit === 'conversation' ? self::HANDOFF['limit'] : self::HANDOFF['unavailable']],
            'note' => null, 'turns_left' => max(0, $settings['conversation_turns'] - $conversation->turns),
        ];
    }

    /** The reason a colleague must answer, told from the question in code; null when nothing matches. */
    public static function told(string $question): ?string
    {
        foreach (self::PATTERNS as $reason => $pattern) {
            if (preg_match($pattern, $question)) {
                return $reason;
            }
        }

        return null;
    }

    /** Work for the team, told from a question the public copy has nothing for; null when nothing matches. */
    public static function forTeam(string $question): ?string
    {
        foreach (self::TEAM_PATTERNS as $reason => $pattern) {
            if (preg_match($pattern, $question)) {
                return $reason;
            }
        }

        return null;
    }

    /** A question back or a "missing" line from the model: one line, no figure the question does not have; clarify must ask. */
    private static function freeText(mixed $text, string $question, bool $asks): ?string
    {
        $text = is_string($text) ? mb_substr(self::clean($text), 0, 300) : '';
        if ($text === '' || ($asks && ! str_ends_with($text, '?'))) {
            return null;
        }
        $have = QuoteCheck::numbers(QuoteCheck::normalize($question));
        foreach (QuoteCheck::numbers(QuoteCheck::normalize($text)) as $number) {
            if (! in_array($number, $have, true)) {
                return null;
            }
        }

        return $text;
    }

    /** The company's row for today; created when missing. */
    private static function today(int $tenant, bool $lock = false): object
    {
        $day = now()->toDateString();
        $query = fn () => PublicCopy::db()->table('advisor_days')->where('tenant_id', $tenant)->where('day', $day);
        $row = $lock ? $query()->lockForUpdate()->first() : $query()->first();
        if ($row === null) {
            PublicCopy::db()->table('advisor_days')->insertOrIgnore(['tenant_id' => $tenant, 'day' => $day]);
            $row = $lock ? $query()->lockForUpdate()->first() : $query()->first();
        }

        return $row;
    }

    /** The day's limit already reached: questions or spend; null when neither. */
    private static function dayLimit(array $settings, ?object $day): ?string
    {
        return match (true) {
            $day === null => null,
            (int) $day->turns >= $settings['daily_turns'] => 'day_turns',
            (float) $day->spend >= $settings['daily_spend'] => 'day_spend',
            default => null,
        };
    }

    /** Add to today's counters in one statement. */
    private static function bump(int $tenant, array $add): void
    {
        $db = PublicCopy::db();
        $day = now()->toDateString();
        $db->table('advisor_days')->insertOrIgnore(['tenant_id' => $tenant, 'day' => $day]);
        $set = [];
        foreach ($add as $column => $n) {
            // Columns are this class's own names; the amount is a number written by sprintf, never input.
            $set[$column] = $db->raw($db->getQueryGrammar()->wrap($column).' + '.(is_float($n) ? sprintf('%.6F', $n) : (int) $n));
        }
        $db->table('advisor_days')->where('tenant_id', $tenant)->where('day', $day)->update($set);
    }

    /** A daily limit stopped the advisor: logged once a day per company. */
    private static function logCap(Tenant $company, array $settings, string $limit): void
    {
        $changed = PublicCopy::db()->table('advisor_days')->where('tenant_id', $company->id)->where('day', now()->toDateString())
            ->whereNull('capped')->update(['capped' => $limit]);
        if ($changed === 1) {
            $day = self::today($company->id);
            ActivityEntry::record('advisor.cap_reached', $company, $company, after: $limit === 'day_spend'
                ? ['cap' => 'Spend a day', 'limit' => Settings::shown('daily_spend', $settings['daily_spend']), 'used' => '$'.number_format((float) $day->spend, 2)]
                : ['cap' => 'Questions a day', 'limit' => number_format($settings['daily_turns']), 'used' => number_format((int) $day->turns)], kind: 'system');
        }
    }

    /** @throws Refused when the visitor asked too often */
    private static function hit(string $key, int $max, int $seconds): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw new Refused('rate_limited', 429, max(1, RateLimiter::availableIn($key)));
        }
        RateLimiter::hit($key, $seconds);
    }

    /** The page the visitor is on: address without the query or fragment (no personal data), or null. */
    public static function page(?string $page): ?string
    {
        if (! is_string($page) || ! preg_match('#^https?://#i', $page)) {
            return null;
        }
        $parts = parse_url($page);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }
        $address = strtolower($parts['scheme']).'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '').($parts['path'] ?? '/');

        return preg_match('/[\s"<>]/', $address) ? null : mb_substr($address, 0, 500);
    }

    private static function productRef(array $products, int $siteId): ?string
    {
        foreach ($products as $p) {
            if ($p['site_id'] === $siteId) {
                return $p['ref'];
            }
        }

        return null;
    }

    /** Control characters out, one line. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\P{C}\n\t]+/u', '', $text)));
    }
}
