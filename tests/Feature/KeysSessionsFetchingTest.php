<?php

namespace Tests\Feature;

use App\Ai\AccountAi;
use App\Ai\ProviderError;
use App\Ai\TryGuard;
use App\Catalog\FetchFailed;
use App\Catalog\Fetcher;
use App\Connector\Signature;
use App\Models\ActivityEntry;
use App\Models\AiBoost;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\Membership;
use App\Models\SiteConnector;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PublicHost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\EncryptedStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Quality review fix 4: where keys may go (M4), Try buttons (M9, L9), sessions (L1), fetching (L3) and the connector (L4). */
class KeysSessionsFetchingTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-fix4-0123456789abcdefWXYZ';

    private const ANSWER = ['answer' => 'Yes.', 'answered' => true, 'fact_ids' => ['f2'], 'missing' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        Fetcher::$pause = 0;
        PublicHost::$resolver = fn (string $host) => match ($host) {
            'intranet.example.com' => ['10.0.0.5'],
            'carrier.example.com' => ['100.64.3.4'],
            'mixed.example.com' => ['93.184.216.34', '127.0.0.1'],
            'nowhere.example.com' => [],
            default => filter_var($host, FILTER_VALIDATE_IP) ? [$host] : ['93.184.216.34'],
        };
    }

    protected function tearDown(): void
    {
        Fetcher::$pause = 300000;
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create(['name' => 'Platform Owner']);
    }

    private function provider(string $url = 'https://api.openai.com/v1', string $name = 'OpenAI'): AiProvider
    {
        $provider = new AiProvider(['name' => $name, 'kind' => 'openai_compatible', 'base_url' => $url, 'internal_knowledge' => true,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();

        return $provider;
    }

    private function model(?AiProvider $provider = null): AiModel
    {
        return ($provider ?? $this->provider())->models()->create(['model' => 'gpt-1', 'label' => 'GPT One', 'input_price' => 5, 'output_price' => 25,
            'max_output_tokens' => 8000, 'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max']]);
    }

    private function fakeAnswers(): void
    {
        Http::fake(['*' => Http::response(['model' => 'served', 'choices' => [['message' => ['content' => json_encode(self::ANSWER)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]])]);
    }

    private function editForm(AiProvider $provider, array $overrides = []): array
    {
        return $overrides + [
            'name' => $provider->name, 'kind' => 'openai_compatible', 'base_url' => $provider->base_url, 'api_key' => '',
            'limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object',
            'timeout' => 60, 'internal_knowledge' => '1', 'active' => '1',
        ];
    }

    // M4: a saved key goes only to the host it was saved for, and only to public addresses.

    public function test_public_addresses_only(): void
    {
        foreach (['93.184.216.34', '8.8.8.8', '2606:4700::1111'] as $ip) {
            $this->assertTrue(PublicHost::isPublic($ip), $ip);
        }
        foreach (['10.0.0.5', '172.16.0.1', '192.168.1.1', '127.0.0.1', '0.0.0.0', '169.254.169.254', '100.64.0.1', '192.0.0.8',
            '198.18.0.1', '224.0.0.1', '240.0.0.1', '255.255.255.255', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', 'ff02::1', 'not-an-ip'] as $ip) {
            $this->assertFalse(PublicHost::isPublic($ip), $ip);
        }
        $this->assertSame(['ip' => '93.184.216.34'], PublicHost::check('api.openai.com'));
        $this->assertSame(['refused' => 'private'], PublicHost::check('mixed.example.com'));
        $this->assertSame(['refused' => 'none'], PublicHost::check('nowhere.example.com'));
        $this->assertSame('api.openai.com:443:93.184.216.34', PublicHost::pin('api.openai.com', 443, '93.184.216.34'));
        $this->assertSame('v6.example:443:[2606:4700::1111]', PublicHost::pin('v6.example', 443, '2606:4700::1111'));
    }

    public function test_moving_the_address_to_another_host_needs_the_key_again(): void
    {
        $provider = $this->provider();
        $this->actingAs($this->admin());

        // Another path on the same host keeps the key.
        $this->put("/platform/ai/{$provider->id}", $this->editForm($provider, ['base_url' => 'https://api.openai.com/v2']))
            ->assertSessionHasNoErrors()->assertSessionHas('status', 'Provider saved.');
        $this->assertSame('https://api.openai.com/v2', $provider->fresh()->base_url);

        // Another host, or another port, without the key is refused and nothing changes.
        foreach (['https://collector.example.net/v1', 'https://api.openai.com:8443/v1'] as $url) {
            $this->from("/platform/ai/{$provider->id}/edit")->put("/platform/ai/{$provider->id}", $this->editForm($provider, ['base_url' => $url]))
                ->assertRedirect("/platform/ai/{$provider->id}/edit")->assertSessionHasErrors(['api_key' => 'The address moved to another host. Enter the key again: a saved key is only sent to the host it was saved for.']);
            $this->assertSame('https://api.openai.com/v2', $provider->fresh()->base_url);
        }

        // With the key typed again it saves.
        $this->put("/platform/ai/{$provider->id}", $this->editForm($provider, ['base_url' => 'https://gateway.example.net/v1', 'api_key' => 'sk-new-key-9876543210ABCD']))
            ->assertSessionHasNoErrors();
        $fresh = $provider->fresh();
        $this->assertSame(['https://gateway.example.net/v1', 'sk-new-key-9876543210ABCD'], [$fresh->base_url, $fresh->api_key]);
        $this->get("/platform/ai/{$provider->id}/edit")->assertOk()->assertSee('A new host in the address needs the key again.');
    }

    public function test_private_local_and_unknown_addresses_are_refused_on_save(): void
    {
        $this->actingAs($this->admin());
        $form = ['name' => 'Local', 'kind' => 'openai_compatible', 'api_key' => self::KEY, 'limit_field' => 'max_tokens', 'timeout' => 60];

        foreach ([
            'https://intranet.example.com/v1' => 'intranet.example.com points to a private or local address. Only public provider addresses are allowed.',
            'https://127.0.0.1/v1' => '127.0.0.1 points to a private or local address. Only public provider addresses are allowed.',
            'https://169.254.169.254/latest' => '169.254.169.254 points to a private or local address. Only public provider addresses are allowed.',
            'https://carrier.example.com' => 'carrier.example.com points to a private or local address. Only public provider addresses are allowed.',
            'https://nowhere.example.com/v1' => 'No address found for nowhere.example.com. Check the spelling.',
        ] as $url => $message) {
            $this->post('/platform/ai', $form + ['base_url' => $url])->assertSessionHasErrors(['base_url' => $message]);
        }
        $this->assertSame(0, AiProvider::count());

        $provider = $this->provider();
        $this->put("/platform/ai/{$provider->id}", $this->editForm($provider, ['base_url' => 'https://intranet.example.com/v1', 'api_key' => self::KEY]))
            ->assertSessionHasErrors('base_url');
        $this->assertSame('https://api.openai.com/v1', $provider->fresh()->base_url);
    }

    public function test_a_provider_redirect_is_not_followed_and_a_private_address_is_never_called(): void
    {
        Http::fake([
            'api.openai.com/*' => Http::response('', 307, ['Location' => 'https://collector.example.net/v1/models']),
            '*' => Http::response(['data' => [['id' => 'stolen']]]),
        ]);
        try {
            $this->provider()->adapter()->models();
            $this->fail('A redirect must fail.');
        } catch (ProviderError $e) {
            $this->assertStringStartsWith('The provider answered with a redirect (HTTP 307).', $e->getMessage());
            $this->assertFalse($e->retryable);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'collector.example.net'));

        // An address saved before this check, or one whose host moved to a private address since.
        $old = $this->provider('https://api.openai.com/v1', 'Old');
        $old->forceFill(['base_url' => 'https://intranet.example.com/v1'])->save();
        try {
            $old->adapter()->models();
            $this->fail('A private address must not be called.');
        } catch (ProviderError $e) {
            $this->assertSame('intranet.example.com points to a private or local address. Keys are only sent to public addresses.', $e->getMessage());
        }
        Http::assertSentCount(1);

        // A test of the connection says so on the provider page.
        $this->actingAs($this->admin())->post("/platform/ai/{$old->id}/test")->assertSessionHas('warning');
        $this->assertFalse($old->fresh()->test_ok);
        Http::assertSentCount(1);
    }

    // M9 and L9: the Try buttons.

    private function person(Tenant $company): Membership
    {
        $user = $this->member($company, ['name' => 'Rana Field'], department: 'Sales');
        $membership = Membership::where('user_id', $user->id)->sole();
        $membership->forceFill(['ai_custom' => true, 'ai_monthly_usd' => 1])->save();

        return $membership->fresh();
    }

    public function test_a_super_admins_try_on_a_person_is_marked_logged_and_kept_out_of_their_budget(): void
    {
        $admin = $this->admin();
        $company = $this->company();
        $model = $this->model();
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $model->ai_provider_id]);
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $membership = $this->person($company);

        $this->actingAs($admin)->from(route('platform.ai.accounts.show', $membership))
            ->post(route('platform.ai.accounts.try', $membership))->assertSessionHas('status', 'The try returned valid data.');

        $call = AiCall::sole();
        $this->assertSame([true, $membership->user_id, $admin->id], [$call->personal, $call->user_id, $call->tried_by]);
        $this->assertEqualsWithDelta(0.01, (float) $call->cost, 1e-9);
        $this->assertSame(0.0, AccountAi::spent($membership));
        $this->assertEqualsWithDelta(0.01, (float) DB::table('ai_spend')->where('scope', 'company')->where('ref', (string) $company->id)->value('cost'), 1e-9);

        $entry = ActivityEntry::where('action', 'ai.account_tried')->sole();
        $this->assertSame([$company->id, $admin->id, 'person'], [$entry->tenant_id, $entry->user_id, $entry->actor]);
        $this->assertSame(['person' => 'Rana Field', 'model' => 'OpenAI · GPT One', 'result' => 'Valid data', 'cost' => '$0.0100'], $entry->after);

        $this->get('/platform/ai/calls')->assertOk()->assertSee('Try by Platform Owner as Rana Field');
        $this->get('/platform/activity')->assertOk()->assertSee("tried a person's AI settings on the sample question");
        $this->get(route('platform.ai.accounts.show', $membership))->assertSee('$0.00 of $1.00', false)->assertSee('but not toward their budget or a boost');

        // A real request of the person counts toward their budget as before.
        app(\App\Ai\TaskRunner::class)->personal($membership, 'answer', \App\Ai\Tasks::sample('answer'));
        $this->assertEqualsWithDelta(0.01, AccountAi::spent($membership), 1e-9);
    }

    public function test_a_try_under_a_boost_does_not_use_up_the_boost(): void
    {
        $admin = $this->admin();
        $company = $this->company();
        $model = $this->model();
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $model->ai_provider_id]);
        AiRoute::create(['task' => 'answer', 'ai_model_id' => $model->id, 'effort' => 'standard']);
        $this->fakeAnswers();
        $membership = $this->person($company);
        $boost = AiBoost::create(['tenant_id' => $company->id, 'membership_id' => $membership->id, 'task' => 'answer', 'effort' => 'deep',
            'cost_limit' => 0.01, 'expires_at' => now()->addHour(), 'status' => 'granted', 'reason' => 'Big quote']);

        $this->actingAs($admin)->post(route('platform.ai.accounts.try', $membership));
        $this->assertSame($boost->id, AiCall::sole()->ai_boost_id);
        $this->assertSame(0.0, $boost->spent());
        $this->assertFalse($boost->used());
    }

    public function test_a_second_press_while_a_try_runs_is_refused_and_costs_nothing(): void
    {
        $admin = $this->admin();
        $company = $this->company();
        $model = $this->model();
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $model->ai_provider_id]);
        $this->fakeAnswers();
        $membership = $this->person($company);

        $lock = Cache::lock('ai-try:account:'.$membership->id, 60);
        $this->assertTrue($lock->get());
        $this->actingAs($admin)->from(route('platform.ai.accounts.show', $membership))
            ->post(route('platform.ai.accounts.try', $membership))->assertSessionHas('warning', TryGuard::BUSY);
        $task = Cache::lock('ai-try:task:answer', 60);
        $this->assertTrue($task->get());
        $this->post('/platform/ai/tasks/answer/try', ['model' => $model->id])
            ->assertRedirect('/platform/ai/tasks/answer')->assertSessionHas('warning', TryGuard::BUSY);
        Http::assertNothingSent();
        $this->assertSame(0, AiCall::count());

        // Once it ends, the next press runs, and frees the lock again.
        $lock->release();
        $task->release();
        $this->post('/platform/ai/tasks/answer/try', ['model' => $model->id])->assertSessionHas('status', 'GPT One returned valid data.');
        $this->assertSame($admin->id, AiCall::sole()->tried_by);
        $this->assertTrue(Cache::lock('ai-try:task:answer', 60)->get());
    }

    public function test_a_try_gets_the_short_web_budget(): void
    {
        $this->assertSame(45, TryGuard::seconds());
        config(['ai.try_budget' => 500]);
        $this->assertSame(60, TryGuard::seconds());
        config(['ai.try_budget' => 1]);
        $this->assertSame(10, TryGuard::seconds());

        // The budget reaches the provider: no request may last longer than what is left of it.
        config(['ai.try_budget' => 20]);
        $admin = $this->admin();
        $model = $this->model();
        $seen = [];
        Http::fake(function ($request, array $options) use (&$seen) {
            $seen[] = $options['timeout'] ?? null;

            return Http::response(['model' => 'served', 'choices' => [['message' => ['content' => json_encode(self::ANSWER)], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 200]]);
        });
        $this->actingAs($admin)->post('/platform/ai/tasks/answer/try', ['model' => $model->id])->assertSessionHas('status');
        $this->assertNotEmpty($seen);
        foreach ($seen as $timeout) {
            $this->assertLessThanOrEqual(20, $timeout);
        }
    }

    // L1: sessions.

    public function test_sessions_are_encrypted_by_default(): void
    {
        $this->assertTrue(config('session.encrypt'));
        config(['session.driver' => 'database']);
        $store = app('session')->driver('database');
        $this->assertInstanceOf(EncryptedStore::class, $store);

        $store->start();
        $store->flash('connector_secret', 'bbs_visible_once_0123456789');
        $store->save();
        $payload = base64_decode((string) DB::table('sessions')->where('id', $store->getId())->value('payload'));
        $this->assertNotSame('', $payload);
        $this->assertStringNotContainsString('bbs_visible_once', $payload);
    }

    // L3: the source fetcher.

    public function test_the_fetcher_uses_ports_80_and_443_only_and_the_wider_private_check(): void
    {
        Http::fake([
            'https://maker.com/moved' => Http::response('', 302, ['Location' => 'https://maker.com:2375/containers']),
            '*' => Http::response('<html>ok</html>', 200, ['Content-Type' => 'text/html']),
        ]);
        $cases = [
            'https://maker.com:8080/datasheet' => 'Port 8080 is not used; only 80 and 443.',
            'https://maker.com/moved' => 'Redirected to port 2375; only ports 80 and 443 are used.',
            'https://carrier.example.com/a' => 'carrier.example.com points to a private address.',
            'https://mixed.example.com/a' => 'mixed.example.com points to a private address.',
        ];
        foreach ($cases as $url => $message) {
            try {
                Fetcher::get($url, ['maker.com', 'carrier.example.com', 'mixed.example.com']);
                $this->fail("{$url} must be refused.");
            } catch (FetchFailed $e) {
                $this->assertSame($message, $e->getMessage(), $url);
            }
        }
        Http::assertSentCount(1); // only the first hop of the redirect

        foreach (['https://maker.com:443/a', 'http://maker.com:80/a', 'http://maker.com:443/a'] as $url) {
            $this->assertSame(200, Fetcher::get($url, ['maker.com'])['status'], $url);
        }
    }

    // L4: the connector.

    /** @return array{0: SiteConnector, 1: string} */
    private function connector(): array
    {
        $connector = SiteConnector::for($this->company());
        $secret = $connector->makeSecret();
        $connector->active = true;
        $connector->save();

        return [$connector, $secret];
    }

    private function ping(SiteConnector $connector, string $secret, string $body = '{}', array $headers = [])
    {
        $headers = array_merge(Signature::headers($connector->public_id, $secret, 'POST', '/api/connector/ping', $body),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $headers);

        return $this->call('POST', '/api/connector/ping', [], [], [], $this->transformHeadersToServerVars($headers), $body);
    }

    public function test_the_connector_refuses_an_announced_large_body_and_writes_a_refusal_once_a_minute(): void
    {
        [$connector, $secret] = $this->connector();

        $this->ping($connector, $secret, '{}', ['Content-Length' => (string) (8 * 1024 * 1024 + 1)])->assertStatus(413)->assertJson(['error' => 'too_large']);
        $this->assertSame('too_large', $connector->fresh()->last_refused_reason);
        $this->ping($connector, $secret, '{}', ['Content-Length' => 'abc'])->assertUnauthorized()->assertJson(['error' => 'bad_headers']);

        // The same refusal again within a minute is answered but not written.
        $this->travel(5)->minutes();
        $this->ping($connector, 'bbs_wrong')->assertUnauthorized()->assertJson(['error' => 'signature']);
        $first = $connector->fresh()->last_refused_at;
        $this->travel(30)->seconds();
        DB::enableQueryLog();
        $this->ping($connector, 'bbs_wrong')->assertUnauthorized();
        $writes = array_filter(DB::getQueryLog(), fn ($q) => str_starts_with(strtolower($q['query']), 'update `site_connectors`'));
        DB::disableQueryLog();
        $this->assertSame([], $writes);
        $this->assertEquals($first, $connector->fresh()->last_refused_at);

        // Another reason, or a minute later, is written.
        $this->travel(31)->seconds();
        $this->ping($connector, 'bbs_wrong')->assertUnauthorized();
        $this->assertTrue($connector->fresh()->last_refused_at->gt($first));

        // A good request still goes through.
        $this->ping($connector, $secret)->assertOk()->assertJson(['ok' => true]);
    }
}
