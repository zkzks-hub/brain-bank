<?php

namespace Tests\Feature;

use App\Advisor\Advisor;
use App\Advisor\Records;
use App\Advisor\Settings;
use App\Connector\Signature;
use App\Models\ActivityEntry;
use App\Models\AdvisorConversation;
use App\Models\AdvisorMessage;
use App\Models\AiCall;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Fact;
use App\Models\SiteConnector;
use App\Models\Tenant;
use App\Publishing\PublicCopy;
use App\Tenancy\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Support\BuildsKnowledge;
use Tests\TestCase;

/**
 * The website advisor (S11 part 1, docs/ADVISOR.md): the site relays its
 * visitors through the signed connector; answers come from the public copy
 * only and are checked in code; a colleague is offered for prices, quotes,
 * stock, design, a person, two unanswered questions, a failed check or a
 * failed model; limits per visitor, conversation and day; ratings; the
 * back office screens, their access and the settings; retention; tenant
 * isolation; and no query of a turn ever touches internal knowledge.
 */
class AdvisorTest extends TestCase
{
    use BuildsKnowledge;
    use RefreshDatabase;

    private const KEY = 'sk-advisor-0000000000000000000';

    private const VISITOR = 'visitor-0123456789abcdef';

    /** @var ?callable */
    private $reply = null;

    /** @var list<string> */
    private array $prompts = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Sleep::fake();
    }

    /** A company with a switched-on site connection, a public copy of MT-100 and MT-200, and the advisor on. */
    private function site(string $name = 'Acme Sensors', bool $on = true): array
    {
        $company = $this->company($name);
        $connector = SiteConnector::for($company);
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();
        $this->family($company, [10 => ['MT-100 tag', 'MT-100'], 11 => ['MT-200 tag', 'MT-200']], 'tags');
        $this->publish($company, [
            501 => [10, 'spec', 'Read range', '6', 'm'],
            502 => [10, 'spec', 'Operating temperature', '-40 to 85', '°C'],
            503 => [10, 'application', 'Mounting surface', 'Metal', null],
            504 => [11, 'spec', 'Operating temperature', '-20 to 70', '°C'],
        ]);
        if ($on) {
            PublicCopy::db()->table('advisor_settings')->insert(['tenant_id' => $company->id, 'enabled' => true, 'conversation_turns' => 12,
                'daily_turns' => 300, 'daily_spend' => 5, 'retention_days' => 90, 'created_at' => now(), 'updated_at' => now()]);
        }

        return [$company, $connector, $secret];
    }

    private function publish(Tenant $company, array $rows): void
    {
        $values = [];
        foreach ($rows as $id => [$site, $kind, $attribute, $value, $unit]) {
            $values[$id] = ['site_id' => $site, 'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
                'batch_number' => 1, 'published_at' => now()];
        }
        PublicCopy::apply($company->id, $values, [], ['batch_number' => 1, 'policy_version' => 1, 'published_at' => now()]);
    }

    /** A provider that may NOT receive internal knowledge, routed for the advisor: the task is public. */
    private function model(): AiModel
    {
        $provider = new AiProvider(['name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com', 'internal_knowledge' => false,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();
        $model = $provider->models()->create(['model' => 'deepseek-1', 'label' => 'DeepSeek One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
        AiRoute::create(['task' => 'advisor_answer', 'ai_model_id' => $model->id, 'effort' => 'light']);

        return $model;
    }

    /** Each model request answers with $answer(prompt) as its JSON. */
    private function fakeModel(callable $answer): void
    {
        if ($this->reply === null) {
            Http::fake(['https://api.deepseek.com/*' => function (HttpRequest $request) {
                $this->prompts[] = $prompt = $request['messages'][1]['content'] ?? '';

                return Http::response([
                    'model' => 'deepseek-1', 'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200],
                    'choices' => [['message' => ['content' => json_encode(($this->reply)($prompt))], 'finish_reason' => 'stop']],
                ]);
            }]);
        }
        $this->reply = $answer;
    }

    /** The JSON list in one <tag> of the prompt. */
    private static function block(string $prompt, string $tag): array
    {
        preg_match('#<'.$tag.'>\s*(.*?)\s*</'.$tag.'>#s', $prompt, $m);

        return json_decode($m[1] ?? '[]', true) ?: [];
    }

    /** The id the prompt gives the fact whose text holds $needle. */
    private static function fact(string $prompt, string $needle): string
    {
        foreach (self::block($prompt, 'facts') as $fact) {
            if (str_contains($fact['text'], $needle)) {
                return $fact['id'];
            }
        }
        self::fail("No fact with \"{$needle}\" in the prompt.");
    }

    private static function product(string $prompt, string $code): string
    {
        foreach (self::block($prompt, 'products') as $product) {
            if (($product['code'] ?? null) === $code) {
                return $product['id'];
            }
        }
        self::fail("No product {$code} in the prompt.");
    }

    private static function answer(array $sentences, array $extra = []): array
    {
        return $extra + ['answered' => true, 'sentences' => $sentences, 'products' => [], 'clarify' => null, 'missing' => null, 'handoff' => 'none',
            'need' => ['industry' => null, 'application' => null, 'surface' => null, 'environment' => null, 'range' => null]];
    }

    private function signed(string $method, string $path, array $body, SiteConnector $connector, string $secret): TestResponse
    {
        $json = $body === [] ? '{}' : json_encode($body);
        $headers = Signature::headers($connector->public_id, $secret, $method, $path, $json)
            + ['Content-Type' => 'application/json', 'Accept' => 'application/json'];

        return $this->call($method, $path, [], [], [], $this->transformHeadersToServerVars($headers), $json);
    }

    /** Start a conversation as the site does, a few seconds ago (a person reads the consent line first). */
    private function start(SiteConnector $connector, string $secret, string $visitor = self::VISITOR): string
    {
        $handle = $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => $visitor, 'consent' => true,
            'page' => 'https://shop.example/tags/mt-100/?utm_source=news&email=a@b.c#top'], $connector, $secret)->assertCreated()->json('conversation');
        AdvisorConversation::query()->where('public_id', $handle)->update(['started_at' => now()->subSeconds(5)]);

        return $handle;
    }

    private function ask(SiteConnector $connector, string $secret, string $handle, string $question, string $visitor = self::VISITOR): TestResponse
    {
        return $this->signed('POST', "/api/connector/advisor/conversations/{$handle}/messages", ['visitor' => $visitor, 'question' => $question], $connector, $secret);
    }

    public function test_an_answer_comes_from_the_public_copy_only_with_numbered_facts_and_product_links(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        // Internal knowledge on the same product: in the core database, never in the public copy.
        $page = $this->source($company, 10, 'page', 'http://rfid.local/p/10/tags');
        $this->said($page, 'Tuning offset', '42', 'dB');
        \App\Knowledge\CrossCheck::product($company->id, 10);
        $this->assertTrue(Fact::query()->where('tenant_id', $company->id)->where('attribute', 'Tuning offset')->exists());

        $this->signed('GET', '/api/connector/advisor/status', [], $connector, $secret)->assertOk()
            ->assertExactJson(['enabled' => true, 'available' => true, 'topics' => ['Tags'], 'retention_days' => 90, 'lead_days' => Advisor::LEAD_DAYS]);
        $handle = $this->start($connector, $secret);
        $conversation = AdvisorConversation::query()->where('public_id', $handle)->sole();
        $this->assertSame('https://shop.example/tags/mt-100/', $conversation->page, 'no query, no fragment');
        $this->assertSame(Advisor::visitor($company->id, self::VISITOR), $conversation->visitor);
        $this->assertNotSame(self::VISITOR, $conversation->visitor);

        $this->fakeModel(fn (string $p) => self::answer([
            ['text' => 'The MT-100 tag reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]],
            ['text' => 'It works from -40 to 85 °C and mounts on metal.', 'facts' => [self::fact($p, 'Operating temperature: -40'), self::fact($p, 'Mounting surface')]],
        ], ['products' => [self::product($p, 'MT-100')], 'need' => ['industry' => 'Logistics', 'application' => 'Steel containers', 'surface' => 'metal', 'environment' => 'outdoors in winter', 'range' => null]]));

        $reply = $this->ask($connector, $secret, $handle, 'Which tag reads far on steel containers outside in winter, and how far?')->assertOk()->json();

        $this->assertSame('answered', $reply['status']);
        $this->assertSame(1, $reply['turn']);
        $this->assertSame([['text' => 'The MT-100 tag reads up to 6 m.', 'sources' => [1]], ['text' => 'It works from -40 to 85 °C and mounts on metal.', 'sources' => [2, 3]]], $reply['answer']);
        $this->assertSame(['n' => 1, 'product' => 'MT-100 tag', 'attribute' => 'Read range', 'value' => '6 m'], $reply['sources'][0]);
        $this->assertSame([['title' => 'MT-100 tag', 'code' => 'MT-100', 'url' => 'http://rfid.local/p/10/']], $reply['products']);
        $this->assertSame(['offered' => false, 'reason' => null, 'say' => null], $reply['handoff']);
        $this->assertSame(Advisor::NOTE, $reply['note']);
        $this->assertSame(11, $reply['turns_left']);

        // The model saw public facts only, and the question.
        $prompt = $this->prompts[0];
        $this->assertStringContainsString('Read range: 6 m', $prompt);
        $this->assertStringNotContainsString('Tuning offset', $prompt);
        $this->assertStringNotContainsString('42', $prompt);
        $this->assertStringContainsString('Acme Sensors', $prompt);

        $message = AdvisorMessage::query()->sole();
        $this->assertSame([501, 502, 503], array_column($message->sources, 'fact_id'));
        $conversation->refresh();
        $this->assertSame(['Tags'], $conversation->families);
        $this->assertSame([10], $conversation->products);
        $this->assertSame(['industry' => 'Logistics', 'application' => 'Steel containers', 'surface' => 'metal', 'environment' => 'outdoors in winter'], $conversation->need);
        $this->assertGreaterThan(0, $conversation->cost);
        $call = AiCall::query()->where('task', 'advisor_answer')->sole();
        $this->assertSame($company->id, $call->tenant_id);
        $this->assertNull($call->user_id);
        $this->assertSame(1, (int) PublicCopy::db()->table('advisor_days')->where('tenant_id', $company->id)->value('turns'));
    }

    public function test_a_turn_reads_no_internal_knowledge(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'It reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));

        $core = [];
        DB::listen(function ($query) use (&$core) {
            if ($query->connectionName === 'core') {
                preg_match_all('/\b(?:from|into|update|join)\s+[`"]?([a-z_]+)/i', str_ireplace('on duplicate key update', '', $query->sql), $m);
                foreach ($m[1] as $table) {
                    $core[$table] = true;
                }
            }
        });
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('status', 'answered');

        // Sign-in of the site, the contract, the AI routing, caps and ledger, the cache: nothing about knowledge.
        $allowed = ['site_connectors', 'tenants', 'subscriptions', 'connector_nonces', 'ai_routes', 'ai_models', 'ai_providers', 'ai_caps', 'ai_spend',
            'ai_calls', 'ai_consents', 'cache', 'cache_locks', 'settings', 'activity_log', 'migrations'];
        $this->assertNotEmpty($core);
        $this->assertSame([], array_values(array_diff(array_keys($core), $allowed)), 'core tables a turn read');
    }

    public function test_the_check_removes_unsupported_sentences_and_products_it_was_not_given(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn (string $p) => self::answer([
            ['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]],
            ['text' => 'It is the best tag on the market.', 'facts' => []],
            ['text' => 'It reads up to 12 m with a good reader.', 'facts' => [self::fact($p, 'Read range')]],
            ['text' => 'Try the XT-900 as well.', 'facts' => ['f99']],
        ], ['products' => ['p9', self::product($p, 'MT-100'), self::product($p, 'MT-200')]]));

        $reply = $this->ask($connector, $secret, $handle, 'How far do the MT-100 and MT-200 read?')->assertOk()->json();

        $this->assertSame('answered', $reply['status']);
        $this->assertSame([['text' => 'The MT-100 reads up to 6 m.', 'sources' => [1]]], $reply['answer']);
        $this->assertSame(['MT-100'], array_column($reply['products'], 'code'), 'MT-200 is not cited; p9 was never given');
        $removed = array_column(AdvisorMessage::query()->sole()->removed, 'reason');
        $this->assertSame(['no_source', 'figure', 'no_source', 'product'], $removed);
    }

    public function test_an_answer_with_nothing_left_after_the_check_offers_the_team_not_a_guess(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'It reads 30 m.', 'facts' => [self::fact($p, 'Read range')]]]));

        $reply = $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->json();

        $this->assertSame('not_answered', $reply['status']);
        $this->assertSame([], $reply['answer']);
        $this->assertSame(['offered' => true, 'reason' => 'unchecked', 'say' => Advisor::HANDOFF['unchecked']], $reply['handoff']);
        $this->assertNull($reply['note']);
    }

    public function test_prices_quotes_stock_and_a_person_go_to_the_team(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));

        // Told in code even when the model says none: the read range is still answered.
        $reply = $this->ask($connector, $secret, $handle, 'How much does the MT-100 cost, and how far does it read?')->assertOk()->json();
        $this->assertSame('answered', $reply['status']);
        $this->assertSame(['offered' => true, 'reason' => 'price', 'say' => Advisor::HANDOFF['price']], $reply['handoff']);

        $this->assertSame('quote', Advisor::told('Can you send me a quotation for 500 tags?'));
        $this->assertSame('stock', Advisor::told('Is the MT-200 in stock?'));
        $this->assertNull(Advisor::told('Does the MT-100 work on stainless steel?'));
        $this->assertNull(Advisor::told('Which tag suits shipping containers?'));
        $this->assertNull(Advisor::told('Can the tag be worn on the human body?'));
        $this->assertSame('person', Advisor::told('I want to speak with a real person'));
        $this->assertSame('person', Advisor::told('Please call me tomorrow'));

        // A person: no model call at all.
        $calls = count($this->prompts);
        $reply = $this->ask($connector, $secret, $handle, 'Can I talk to an engineer please?')->assertOk()->json();
        $this->assertSame('handoff', $reply['status']);
        $this->assertSame('person', $reply['handoff']['reason']);
        $this->assertCount($calls, $this->prompts);

        // The model's own reason (design) is kept.
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 mounts on metal.', 'facts' => [self::fact($p, 'Mounting surface')]]], ['answered' => false, 'handoff' => 'design', 'missing' => 'A layout of readers is not in the product information.']));
        $reply = $this->ask($connector, $secret, $handle, 'Design me a reader layout for a yard of steel MT-100 containers')->assertOk()->json();
        $this->assertSame('partial', $reply['status']);
        $this->assertSame('design', $reply['handoff']['reason']);
        $this->assertSame('A layout of readers is not in the product information.', $reply['say']);
        $this->assertSame('design', AdvisorConversation::query()->sole()->handoff_reason, 'the latest reason');
        $this->assertNotNull(AdvisorConversation::query()->sole()->handoff_at);
    }

    public function test_two_questions_without_an_answer_in_a_row_hand_over_without_any_model_call(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn () => self::fail('No model call when nothing in the public copy matches.'));

        $first = $this->ask($connector, $secret, $handle, 'Do you sell coffee machines?')->assertOk()->json();
        $this->assertSame('not_answered', $first['status']);
        $this->assertSame(Advisor::NOT_COVERED, $first['say']);
        $this->assertFalse($first['handoff']['offered']);

        $second = $this->ask($connector, $secret, $handle, 'What about espresso grinders?')->assertOk()->json();
        $this->assertSame(['offered' => true, 'reason' => 'unanswered', 'say' => Advisor::HANDOFF['unanswered']], $second['handoff']);
        $this->assertSame([], $this->prompts);
        $this->assertSame(2, Records::unanswered($company->id)->count());
    }

    public function test_a_model_that_fails_or_is_not_routed_offers_the_team(): void
    {
        [$company, $connector, $secret] = $this->site();
        $handle = $this->start($connector, $secret);

        // No route yet.
        $reply = $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->json();
        $this->assertSame('failed', $reply['status']);
        $this->assertSame(['offered' => true, 'reason' => 'unavailable', 'say' => Advisor::HANDOFF['unavailable']], $reply['handoff']);

        // A provider that keeps failing: still an answer for the site, never an error.
        $this->model();
        Http::fake(['https://api.deepseek.com/*' => Http::response(['error' => ['message' => 'overloaded']], 503)]);
        $reply = $this->ask($connector, $secret, $handle, 'What temperature does the MT-200 take?')->assertOk()->json();
        $this->assertSame('failed', $reply['status']);
        $this->assertSame('unavailable', $reply['handoff']['reason']);
        $this->assertSame(0, AdvisorMessage::query()->where('status', 'running')->count());
    }

    public function test_follow_ups_keep_the_family_and_see_the_earlier_question_as_context(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $handle = $this->start($connector, $secret);
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk();

        $this->fakeModel(fn (string $p) => self::answer([['text' => 'It works from -40 to 85 °C.', 'facts' => [self::fact($p, '-40 to 85')]]]));
        $this->ask($connector, $secret, $handle, 'And what temperature range?')->assertOk()->assertJsonPath('status', 'answered');

        $context = self::block($this->prompts[1], 'conversation');
        $this->assertSame([['question' => 'How far does the MT-100 read?', 'answer' => 'The MT-100 reads up to 6 m.']], $context);
        $this->assertSame(['Tags'], self::block($this->prompts[1], 'families'));
    }

    public function test_limits_per_visitor_conversation_and_day(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));

        // Consent first; a well-formed visitor id.
        $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => self::VISITOR], $connector, $secret)->assertStatus(422)->assertJsonPath('fields', ['consent']);
        $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => 'short', 'consent' => true], $connector, $secret)->assertStatus(422);

        // Too fast after opening.
        $handle = $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => self::VISITOR, 'consent' => true], $connector, $secret)->json('conversation');
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertStatus(429)->assertJsonPath('error', 'too_fast')->assertHeader('Retry-After');
        AdvisorConversation::query()->where('public_id', $handle)->update(['started_at' => now()->subSeconds(5)]);

        // Length, another visitor, another company.
        $this->ask($connector, $secret, $handle, str_repeat('a', 501))->assertStatus(422)->assertExactJson(['error' => 'question']);
        $this->ask($connector, $secret, $handle, 'How far?', 'visitor-ffffffffffffffff')->assertNotFound();
        [$other, $otherConnector, $otherSecret] = $this->site('Other Co');
        $this->ask($otherConnector, $otherSecret, $handle, 'How far?')->assertNotFound()->assertExactJson(['error' => 'not_found']);

        // One question at a time.
        $c = AdvisorConversation::query()->where('public_id', $handle)->sole();
        $running = AdvisorMessage::query()->create(['tenant_id' => $company->id, 'conversation_id' => $c->id, 'turn' => 1, 'question' => 'x', 'status' => 'running', 'created_at' => now()]);
        $c->forceFill(['turns' => 1])->save();
        $this->ask($connector, $secret, $handle, 'How far does it read?')->assertStatus(409)->assertJsonPath('error', 'busy');
        // A turn cut off long ago does not block the conversation.
        $running->forceFill(['created_at' => now()->subMinutes(5)])->save();
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('turn', 2);
        $this->assertSame('failed', $running->refresh()->status);

        // The conversation's turns.
        PublicCopy::db()->table('advisor_settings')->where('tenant_id', $company->id)->update(['conversation_turns' => 3]);
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('turns_left', 0);
        $limited = $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->json();
        $this->assertSame('limited', $limited['status']);
        $this->assertSame(['offered' => true, 'reason' => 'limit', 'say' => Advisor::HANDOFF['limit']], $limited['handoff']);
        $this->assertSame(3, AdvisorMessage::query()->where('conversation_id', $c->id)->count(), 'a limited turn is not stored');

        // The visitor's rate: 6 a minute.
        RateLimiter::clear('advisor:q:'.$company->id.':'.$c->visitor.':m');
        PublicCopy::db()->table('advisor_settings')->where('tenant_id', $company->id)->update(['conversation_turns' => 30]);
        for ($i = 0; $i < Advisor::VISITOR_MINUTE; $i++) {
            $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk();
        }
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertStatus(429)->assertJsonPath('error', 'rate_limited');

        // An idle conversation is over.
        $c->refresh()->forceFill(['last_at' => now()->subHours(3)])->save();
        $this->ask($connector, $secret, $handle, 'Still there?', self::VISITOR)->assertStatus(410)->assertJsonPath('error', 'ended');
    }

    public function test_daily_limits_stop_the_advisor_and_are_logged_once(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));
        $handle = $this->start($connector, $secret);

        PublicCopy::db()->table('advisor_settings')->where('tenant_id', $company->id)->update(['daily_spend' => 0.5]);
        PublicCopy::db()->table('advisor_days')->where('tenant_id', $company->id)->update(['spend' => 0.4999]);
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('status', 'answered');
        // That answer passed the limit: the next is stopped, and the log says so once.
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('status', 'limited')->assertJsonPath('handoff.reason', 'unavailable');
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('status', 'limited');
        $entry = ActivityEntry::query()->where('action', 'advisor.cap_reached')->sole();
        $this->assertSame('Spend a day', $entry->after['cap']);
        $this->assertSame('system', $entry->actor);
        $this->signed('GET', '/api/connector/advisor/status', [], $connector, $secret)->assertJsonPath('available', false);
        $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => 'visitor-abcdefabcdefabcd', 'consent' => true], $connector, $secret)
            ->assertStatus(429)->assertExactJson(['error' => 'limited']);

        // Questions a day.
        PublicCopy::db()->table('advisor_days')->where('tenant_id', $company->id)->update(['spend' => 0, 'turns' => 300]);
        PublicCopy::db()->table('advisor_settings')->where('tenant_id', $company->id)->update(['daily_spend' => 5]);
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk()->assertJsonPath('status', 'limited');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'advisor.cap_reached')->count(), 'once a day');
    }

    public function test_off_unsigned_and_paused_requests_are_refused(): void
    {
        [$company, $connector, $secret] = $this->site(on: false);
        $this->signed('GET', '/api/connector/advisor/status', [], $connector, $secret)->assertOk()->assertExactJson(['enabled' => false, 'available' => false, 'topics' => [], 'retention_days' => 90, 'lead_days' => Advisor::LEAD_DAYS]);
        $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => self::VISITOR, 'consent' => true], $connector, $secret)
            ->assertForbidden()->assertExactJson(['error' => 'advisor_off']);
        $this->postJson('/api/connector/advisor/conversations', ['visitor' => self::VISITOR, 'consent' => true])->assertUnauthorized();
        $this->assertSame(0, AdvisorConversation::query()->count());

        // A company without a running contract: the connector stops, as for its people.
        $company->subscriptions()->update(['status' => 'suspended']);
        $this->signed('GET', '/api/connector/advisor/status', [], $connector, $secret)->assertForbidden()->assertExactJson(['error' => 'paused']);
    }

    public function test_ratings(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]]));
        $handle = $this->start($connector, $secret);
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read?')->assertOk();
        $rate = fn (int $turn, ?string $rating, string $visitor = self::VISITOR) => $this->signed('POST', "/api/connector/advisor/conversations/{$handle}/feedback",
            ['visitor' => $visitor, 'turn' => $turn, 'rating' => $rating], $connector, $secret);

        $rate(1, 'down')->assertOk();
        $this->assertSame('down', AdvisorMessage::query()->sole()->rating);
        $rate(1, null)->assertOk();
        $this->assertNull(AdvisorMessage::query()->sole()->rating);
        $rate(1, 'up')->assertOk();
        $rate(2, 'up')->assertNotFound();
        $rate(1, 'great')->assertStatus(422);
        $rate(1, 'down', 'visitor-ffffffffffffffff')->assertNotFound();
        $this->assertSame('up', AdvisorMessage::query()->sole()->rating);
        $this->assertSame(1, Records::numbers($company->id)['up']);
    }

    public function test_the_back_office_screens_show_conversations_to_the_right_people(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]],
            ['products' => [self::product($p, 'MT-100')]]));
        $handle = $this->start($connector, $secret);
        $this->ask($connector, $secret, $handle, 'How far does the MT-100 read <b>outdoors</b>?')->assertOk();
        $this->ask($connector, $secret, $handle, 'Do you sell coffee machines?')->assertOk()->assertJsonPath('status', 'not_answered');
        $c = AdvisorConversation::query()->sole();

        $sales = $this->member($company, [], 'member', 'Sales');            // M3
        $engineer = $this->member($company, [], 'member', 'Site Engineer'); // no M3
        $ceo = $this->ceo($company);

        foreach ([route('advisor'), route('advisor.questions'), route('advisor.show', $c->id), route('advisor.settings')] as $url) {
            $this->actingAs($engineer)->get($url)->assertNotFound();
        }
        $this->actingAs($sales)->get(route('advisor'))->assertOk()
            ->assertSee('How far does the MT-100 read &lt;b&gt;outdoors&lt;/b&gt;?', false)->assertDontSee('<b>outdoors</b>', false)
            ->assertSee('Questions today')->assertSeeInOrder(['Advisor', 'Website advisor']);
        $this->actingAs($sales)->get(route('advisor.questions'))->assertOk()->assertSee('Do you sell coffee machines?')->assertDontSee('read &lt;b&gt;');
        $this->actingAs($sales)->get(route('advisor.show', $c->id))->assertOk()
            ->assertSee('The MT-100 reads up to 6 m.')->assertSee('MT-100 tag: Read range: 6 m')->assertSee('http://rfid.local/p/10/')
            ->assertDontSee('$0.')->assertDontSee(route('knowledge.facts.show', 501));
        $this->actingAs($sales)->get(route('advisor.settings'))->assertNotFound();
        $this->actingAs($sales)->get(route('advisor', ['show' => 'down']))->assertOk()->assertSee('No conversation matches.');

        $this->actingAs($ceo)->get(route('advisor.show', $c->id))->assertOk()->assertSee('$0.');
        $this->actingAs($ceo)->get(route('advisor'))->assertOk()->assertSee('Spend today')->assertSee('of $5.00 a day');

        // Another company's conversation: not found.
        [$other] = $this->site('Other Co');
        $otherCeo = $this->ceo($other);
        $this->actingAs($otherCeo)->get(route('advisor.show', $c->id))->assertNotFound();
    }

    public function test_ceos_change_the_settings_within_bounds_and_it_is_logged(): void
    {
        [$company] = $this->site(on: false);
        $ceo = $this->ceo($company);
        $this->actingAs($ceo)->get(route('advisor.settings'))->assertOk()->assertSee('Off until you switch it on');

        $this->actingAs($ceo)->put(route('advisor.save'), ['enabled' => '1', 'conversation_turns' => 99, 'daily_turns' => 300, 'daily_spend' => '5', 'retention_days' => 90])
            ->assertSessionHasErrors('conversation_turns');
        $this->assertFalse(Settings::for($company->id)['enabled']);

        // Switching on needs a passing test run on the setup visitors get (S11 part 3, AdvisorGatesTest).
        $model = $this->model();
        $this->actingAs($ceo)->put(route('advisor.save'), ['enabled' => '1', 'conversation_turns' => 8, 'daily_turns' => 300, 'daily_spend' => '2.50', 'retention_days' => 30])
            ->assertSessionHasErrors('enabled');
        $this->assertFalse(Settings::for($company->id)['enabled']);
        $run = \App\Models\AdvisorTestRun::query()->create(['tenant_id' => $company->id, 'ai_model_id' => $model->id, 'provider' => 'DeepSeek', 'model' => 'deepseek-1',
            'label' => 'DeepSeek One', 'effort' => 'light', 'prompt_version' => 'v1', 'status' => 'done', 'passed' => true, 'cases' => 70, 'started_by' => $ceo->id]);

        $this->actingAs($ceo)->put(route('advisor.save'), ['enabled' => '1', 'conversation_turns' => 8, 'daily_turns' => 300, 'daily_spend' => '2.50', 'retention_days' => 30])
            ->assertRedirect(route('advisor.settings'));
        $saved = Settings::for($company->id);
        $this->assertTrue($saved['enabled']);
        $this->assertSame([8, 2.5, 30], [$saved['conversation_turns'], $saved['daily_spend'], $saved['retention_days']]);
        $entry = ActivityEntry::query()->where('action', 'advisor.settings_changed')->sole();
        $this->assertSame(['enabled' => 'Off', 'conversation_turns' => '12', 'daily_spend' => '$5.00', 'retention_days' => '90'], $entry->before);
        $this->assertSame(['enabled' => 'On', 'conversation_turns' => '8', 'daily_spend' => '$2.50', 'retention_days' => '30',
            'test runs' => '#'.$run->id.' (DeepSeek · DeepSeek One · Light) passed'], $entry->after);
        $this->assertSame($ceo->id, $entry->user_id);
        $this->actingAs($ceo)->get(route('activity'))->assertOk()->assertSee('changed the website advisor', false)->assertSee('Questions in one conversation');

        // The same again: nothing logged.
        $this->actingAs($ceo)->put(route('advisor.save'), ['enabled' => '1', 'conversation_turns' => 8, 'daily_turns' => 300, 'daily_spend' => '2.5', 'retention_days' => 30])
            ->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(1, ActivityEntry::query()->where('action', 'advisor.settings_changed')->count());

        // The Super Admin inside the company may too.
        $admin = \App\Models\User::factory()->create(['is_super_admin' => true, 'two_factor_secret' => \App\Auth\Totp::newSecret(), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($admin)->withSession([Workspace::SESSION_KEY => $company->id])->get(route('advisor.settings'))->assertOk();
    }

    public function test_retention_deletes_old_conversations_but_keeps_enquiries_longer(): void
    {
        [$company, $connector, $secret] = $this->site();
        $make = fn (int $daysAgo, bool $lead = false) => AdvisorConversation::query()->create(['tenant_id' => $company->id, 'public_id' => \Illuminate\Support\Str::random(32),
            'visitor' => str_repeat('a', 64), 'turns' => 1, 'started_at' => now()->subDays($daysAgo), 'last_at' => now()->subDays($daysAgo), 'lead_at' => $lead ? now()->subDays($daysAgo) : null]);
        $old = $make(91);
        $young = $make(10);
        $lead = $make(400, true);
        $ancient = $make(Advisor::LEAD_DAYS + 1, true);
        AdvisorMessage::query()->create(['tenant_id' => $company->id, 'conversation_id' => $old->id, 'turn' => 1, 'question' => 'old', 'status' => 'not_answered', 'created_at' => now()->subDays(91)]);

        $this->assertSame(2, Records::prune());
        $this->assertEqualsCanonicalizing([$young->id, $lead->id], AdvisorConversation::query()->pluck('id')->all());
        $this->assertSame(0, AdvisorMessage::query()->count());
    }

    public function test_the_task_is_public_and_its_prompt_files_are_complete(): void
    {
        $this->assertFalse(\App\Ai\Tasks::internal('advisor_answer'));
        $this->assertArrayNotHasKey('advisor_answer', \App\Ai\Tasks::personal());
        $sample = \App\Ai\Tasks::sample('advisor_answer');
        $prompt = \App\Ai\Tasks::prompt('advisor_answer', $sample);
        $this->assertStringContainsString('MT-100 Mount-on-metal tag: Read range: 6 m', $prompt);
        $this->assertSame([], \App\Ai\Schema::errors(self::answer([['text' => 'x', 'facts' => ['f1']]]), \App\Ai\Tasks::schema('advisor_answer')));
    }

    public function test_the_enquiry_brief_goes_to_the_sites_form_and_the_sent_form_makes_an_enquiry(): void
    {
        [$company, $connector, $secret] = $this->site();
        $this->model();
        $this->fakeModel(fn (string $p) => self::answer([['text' => 'The MT-100 tag reads up to 6 m.', 'facts' => [self::fact($p, 'Read range')]]],
            ['products' => [self::product($p, 'MT-100')], 'need' => ['industry' => 'Logistics', 'application' => 'Steel containers', 'surface' => null, 'environment' => null, 'range' => null]]));
        $started = $this->signed('POST', '/api/connector/advisor/conversations', ['visitor' => self::VISITOR, 'consent' => true, 'page' => 'https://shop.example/tags/'],
            $connector, $secret)->assertCreated()->json();
        $conversation = AdvisorConversation::query()->where('public_id', $started['conversation'])->sole();
        $this->assertSame('W-'.$conversation->id, $started['ref']);
        $conversation->forceFill(['started_at' => now()->subSeconds(5)])->save();
        $handle = $started['conversation'];

        $this->ask($connector, $secret, $handle, 'Which tag reads far on steel containers?')->assertOk();
        $this->ask($connector, $secret, $handle, 'What is the price of 500 MT-100 tags?')->assertOk()->assertJsonPath('handoff.reason', 'price');

        $post = fn (string $what, string $visitor = self::VISITOR) => $this->signed('POST', "/api/connector/advisor/conversations/{$handle}/{$what}",
            ['visitor' => $visitor], $connector, $secret);
        $brief = $post('brief')->assertOk()->json();
        $this->assertSame(['conversation' => $handle, 'ref' => 'W-'.$conversation->id], array_intersect_key($brief, ['conversation' => 1, 'ref' => 1]));
        $this->assertSame(implode("\n", [
            'Website chat W-'.$conversation->id,
            'Asked on: https://shop.example/tags/',
            '',
            'What they need',
            'Industry: Logistics',
            'Application: Steel containers',
            '',
            'Products they were shown',
            'MT-100 tag (MT-100): http://rfid.local/p/10/',
            '',
            'Their questions',
            '1. Which tag reads far on steel containers?',
            '2. What is the price of 500 MT-100 tags?',
            '',
            'Passed to the team for: Price',
        ]), $brief['brief']);
        $this->assertStringNotContainsString(self::VISITOR, $brief['brief']);
        $this->assertStringNotContainsString($handle, $brief['brief'], 'the handle stays the site\'s secret');

        // Another visitor, an unknown handle, another company: not found.
        $post('brief', 'visitor-ffffffffffffffff')->assertNotFound()->assertExactJson(['error' => 'not_found']);
        $post('lead', 'visitor-ffffffffffffffff')->assertNotFound();
        $this->signed('POST', '/api/connector/advisor/conversations/'.str_repeat('a', 32).'/lead', ['visitor' => self::VISITOR], $connector, $secret)->assertNotFound();
        [, $otherConnector, $otherSecret] = $this->site('Other Co');
        $this->signed('POST', "/api/connector/advisor/conversations/{$handle}/lead", ['visitor' => self::VISITOR], $otherConnector, $otherSecret)->assertNotFound();
        $this->assertNull($conversation->refresh()->lead_at);

        // The form was sent: an enquiry, once; an ended conversation still takes it (forms are filled in later).
        $conversation->forceFill(['last_at' => now()->subHours(3)])->save();
        $this->ask($connector, $secret, $handle, 'One more question?')->assertStatus(410);
        $post('lead')->assertOk()->assertExactJson(['ok' => true, 'ref' => 'W-'.$conversation->id, 'first' => true]);
        $at = $conversation->refresh()->lead_at;
        $this->assertNotNull($at);
        $this->travel(5)->minutes();
        $post('lead')->assertOk()->assertJsonPath('first', false);
        $this->assertTrue($at->equalTo($conversation->refresh()->lead_at));
        $post('brief')->assertOk();
        $this->assertSame(1, Records::numbers($company->id)['leads']);
        $this->assertSame([$conversation->id], Records::conversations($company->id, 'lead')->pluck('id')->all());
        $this->assertSame([], Records::conversations($company->id, 'down')->pluck('id')->all());

        // Briefs are limited per visitor (each one reads the conversation).
        for ($i = 2; $i < Advisor::BRIEFS_HOUR; $i++) {
            $post('brief')->assertOk();
        }
        $post('brief')->assertStatus(429)->assertExactJson(['error' => 'rate_limited'])->assertHeader('Retry-After');
        $post('lead')->assertOk();
    }

    public function test_the_back_office_finds_a_reference_and_shows_enquiries(): void
    {
        [$company] = $this->site();
        $make = fn (Tenant $c, bool $lead) => AdvisorConversation::query()->create(['tenant_id' => $c->id, 'public_id' => \Illuminate\Support\Str::random(32),
            'visitor' => str_repeat('a', 64), 'turns' => 1, 'started_at' => now(), 'last_at' => now(), 'lead_at' => $lead ? now() : null]);
        $lead = $make($company, true);
        AdvisorMessage::query()->create(['tenant_id' => $company->id, 'conversation_id' => $lead->id, 'turn' => 1, 'question' => 'Tags for steel drums?', 'status' => 'not_answered', 'created_at' => now()]);
        [$other] = $this->site('Other Co');
        $foreign = $make($other, true);
        $ceo = $this->ceo($company);

        $this->assertSame($lead->id, Advisor::fromRef(' w-'.$lead->id.' '));
        $this->assertSame($lead->id, Advisor::fromRef('W'.$lead->id));
        $this->assertNull(Advisor::fromRef('X-1'));
        $this->actingAs($ceo)->get(route('advisor', ['ref' => 'w-'.$lead->id]))->assertRedirect(route('advisor.show', $lead->id));
        $this->actingAs($ceo)->get(route('advisor.show', $lead->id))->assertOk()->assertSee('Reference W-'.$lead->id)->assertSee('Enquiry sent');
        $this->actingAs($ceo)->get(route('advisor', ['ref' => 'W-'.$foreign->id]))->assertOk()
            ->assertSee('No conversation of Acme Sensors has the reference W-'.$foreign->id)->assertSee('aria-invalid="true"', false);
        $this->actingAs($ceo)->get(route('advisor', ['ref' => '<script>x</script>']))->assertOk()->assertDontSee('<script>x</script>', false);
        $this->actingAs($ceo)->get(route('advisor', ['show' => 'lead']))->assertOk()->assertSee('Tags for steel drums?')->assertSee('Enquiry sent')
            ->assertSee('1 sent an enquiry');
    }
}
