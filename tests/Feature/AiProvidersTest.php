<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProvidersTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-test-0123456789abcdefWXYZ';

    private function admin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    private function newProvider(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'OpenAI', 'kind' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1/', 'api_key' => self::KEY,
            'limit_field' => 'max_completion_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_schema',
            'timeout' => 60, 'internal_knowledge' => '0',
        ];
    }

    public function test_only_the_super_admin_reaches_the_ai_screens(): void
    {
        $this->get('/platform/ai')->assertRedirect('/');
        $this->post('/platform/ai', $this->newProvider())->assertRedirect('/');

        $company = $this->company();
        $provider = AiProvider::create(['name' => 'X', 'kind' => 'anthropic', 'base_url' => 'https://api.anthropic.com']);
        $this->actingAs($this->ceo($company));
        foreach (['/platform/ai', '/platform/ai/new', "/platform/ai/{$provider->id}", "/platform/ai/{$provider->id}/edit",
            "/platform/ai/{$provider->id}/models/new"] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/platform/ai', $this->newProvider())->assertNotFound();
        $this->post("/platform/ai/{$provider->id}/test")->assertNotFound();
        $this->assertSame(1, AiProvider::count());
    }

    public function test_a_saved_key_is_encrypted_and_never_appears_in_a_page_or_the_log(): void
    {
        $this->actingAs($this->admin());
        $this->get('/platform/ai/new?preset=deepseek')->assertOk()->assertSee('https://api.deepseek.com')->assertSee('value="max_tokens" selected', false);

        $response = $this->post('/platform/ai', $this->newProvider());
        $provider = AiProvider::sole();
        $response->assertRedirect(route('platform.ai.show', $provider));

        $this->assertSame(self::KEY, $provider->api_key);
        $this->assertSame('WXYZ', $provider->key_hint);
        $this->assertSame('https://api.openai.com/v1', $provider->base_url);
        $raw = DB::table('ai_providers')->value('api_key');
        $this->assertStringNotContainsString(self::KEY, $raw);
        $this->assertStringNotContainsString(self::KEY, $provider->toJson());

        foreach (['/platform/ai', "/platform/ai/{$provider->id}", "/platform/ai/{$provider->id}/edit", '/platform/activity'] as $path) {
            $this->get($path)->assertOk()->assertDontSee(self::KEY)->assertDontSee('0123456789abcdef');
        }
        $this->get("/platform/ai/{$provider->id}")->assertSee('Saved, ends in WXYZ');

        $entry = ActivityEntry::where('action', 'ai.provider_created')->sole();
        $this->assertNull($entry->tenant_id);
        $this->assertSame('ai_provider', $entry->subject_type);
        $this->assertStringNotContainsString('0123456789', json_encode($entry->after));
    }

    public function test_editing_keeps_the_key_unless_a_new_one_is_typed(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider());
        $provider = AiProvider::sole();
        $provider->forceFill(['tested_at' => now(), 'test_ok' => true, 'test_note' => 'Connected.'])->save();

        $this->put("/platform/ai/{$provider->id}", $this->newProvider(['api_key' => '', 'internal_knowledge' => '1', 'active' => '1']))->assertRedirect();
        $provider->refresh();
        $this->assertSame(self::KEY, $provider->api_key);
        $this->assertTrue($provider->internal_knowledge);
        $this->assertTrue($provider->test_ok, 'the test result stays when the key and address stay');

        $this->put("/platform/ai/{$provider->id}", $this->newProvider(['api_key' => 'sk-new-key-9876543210', 'internal_knowledge' => '1', 'active' => '1']))->assertRedirect();
        $provider->refresh();
        $this->assertSame('sk-new-key-9876543210', $provider->api_key);
        $this->assertNull($provider->test_ok, 'a new key needs a new test');

        $entry = ActivityEntry::where('action', 'ai.provider_updated')->latest('id')->first();
        $this->assertSame(['api_key' => '(changed)'], $entry->after);
        $this->assertStringNotContainsString('9876543210', json_encode([$entry->before, $entry->after]));

        $this->put("/platform/ai/{$provider->id}", $this->newProvider(['api_key' => '', 'internal_knowledge' => '1', 'active' => '0']));
        $this->assertFalse($provider->fresh()->active);
    }

    public function test_the_provider_form_refuses_bad_values(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider(['base_url' => 'http://api.openai.com/v1']))->assertSessionHasErrors('base_url');
        $this->post('/platform/ai', $this->newProvider(['api_key' => '']))->assertSessionHasErrors('api_key');
        $this->post('/platform/ai', $this->newProvider(['api_key' => 'sk has spaces in it']))->assertSessionHasErrors('api_key');
        $this->post('/platform/ai', $this->newProvider(['kind' => 'gemini']))->assertSessionHasErrors('kind');
        $this->post('/platform/ai', $this->newProvider(['limit_field' => 'tokens']))->assertSessionHasErrors('limit_field');
        $this->post('/platform/ai', $this->newProvider());
        $this->post('/platform/ai', $this->newProvider())->assertSessionHasErrors('name');
        $this->assertSame(1, AiProvider::count());
    }

    public function test_test_connection_lists_models_and_reports_missing_ones(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider());
        $provider = AiProvider::sole();
        $provider->models()->create(['model' => 'gpt-5.5', 'label' => 'GPT', 'effort' => []]);
        $provider->models()->create(['model' => 'retired-one', 'label' => 'Old', 'effort' => []]);

        Http::fake(['api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5.5'], ['id' => 'gpt-5.5-mini']]])]);
        $this->post("/platform/ai/{$provider->id}/test")->assertRedirect()->assertSessionHas('warning');

        Http::assertSent(fn ($request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer '.self::KEY));
        $provider->refresh();
        $this->assertTrue($provider->test_ok);
        $this->assertSame('Connected. 2 models available to this key. Not found: retired-one.', $provider->test_note);
        $this->assertSame(['ok' => true, 'note' => $provider->test_note], ActivityEntry::where('action', 'ai.provider_tested')->sole()->after);
    }

    public function test_a_failed_test_is_saved_without_the_key(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider());
        $provider = AiProvider::sole();

        Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided: '.self::KEY.'.']], 401)]);
        $this->post("/platform/ai/{$provider->id}/test")->assertSessionHas('warning');

        $provider->refresh();
        $this->assertFalse($provider->test_ok);
        $this->assertStringStartsWith('Failed. HTTP 401.', $provider->test_note);
        $this->assertStringNotContainsString('0123456789', $provider->test_note);
        $this->get("/platform/ai/{$provider->id}")->assertSee('The last test failed')->assertDontSee('0123456789abcdef');
    }

    public function test_a_key_that_can_no_longer_be_decrypted_fails_cleanly(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider());
        $provider = AiProvider::sole();

        // As after APP_KEY was replaced on the server: the stored text was encrypted with another key.
        DB::table('ai_providers')->update(['api_key' => (new Encrypter(random_bytes(32), 'AES-256-CBC'))->encryptString(self::KEY)]);
        Http::fake();
        $this->post("/platform/ai/{$provider->id}/test")->assertSessionHas('warning');
        Http::assertNothingSent();
        $this->assertStringContainsString('can no longer be read', $provider->fresh()->test_note);
        $this->get("/platform/ai/{$provider->id}/edit")->assertOk();

        // Typing the key again repairs it.
        $this->put("/platform/ai/{$provider->id}", $this->newProvider(['api_key' => 'sk-typed-again-1234', 'active' => '1']))->assertRedirect();
        $this->assertSame('sk-typed-again-1234', $provider->fresh()->api_key);
        $this->assertNull($provider->fresh()->test_ok);
    }

    public function test_models_are_added_with_the_providers_effort_defaults_and_edited(): void
    {
        $this->actingAs($this->admin());
        $this->post('/platform/ai', $this->newProvider(['name' => 'Anthropic', 'kind' => 'anthropic', 'base_url' => 'https://api.anthropic.com']));
        $provider = AiProvider::sole();

        $this->get("/platform/ai/{$provider->id}/models/new")->assertOk()->assertSee('value="max"', false);
        $this->post("/platform/ai/{$provider->id}/models", [
            'model' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5', 'input_price' => '4', 'output_price' => '20', 'cached_input_price' => '0.2',
            'max_output_tokens' => 16000, 'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max'],
        ])->assertRedirect(route('platform.ai.show', $provider));

        $model = AiModel::sole();
        $this->assertSame('max', $model->effortFor('maximum'));
        $this->assertSame('4.0000', $model->input_price);
        $this->get("/platform/ai/{$provider->id}")->assertSee('Claude Opus 5.5')->assertSee('low · medium · high · max');

        $this->post("/platform/ai/{$provider->id}/models", ['model' => 'claude-opus-5-5', 'label' => 'Again', 'input_price' => 1, 'output_price' => 1, 'max_output_tokens' => 10])
            ->assertSessionHasErrors('model');
        $this->post("/platform/ai/{$provider->id}/models", ['model' => 'has space', 'label' => 'X', 'input_price' => 1, 'output_price' => 1, 'max_output_tokens' => 10,
            'effort' => ['light' => 'LOW!']])->assertSessionHasErrors(['model', 'effort.light']);

        $this->put("/platform/ai/{$provider->id}/models/{$model->id}", [
            'model' => 'claude-opus-5-5', 'label' => 'Claude Opus 5.5', 'input_price' => '4', 'output_price' => '20', 'cached_input_price' => '0.2',
            'max_output_tokens' => 16000, 'effort' => ['light' => '', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max'], 'active' => '0',
        ])->assertRedirect();
        $model->refresh();
        $this->assertNull($model->effortFor('light'));
        $this->assertFalse($model->active);
        $this->assertSame(['ai.model_created', 'ai.model_updated'], ActivityEntry::where('subject_type', 'ai_model')->orderBy('id')->pluck('action')->all());

        // A model is only reached through its own provider.
        $other = AiProvider::create(['name' => 'Other', 'kind' => 'anthropic', 'base_url' => 'https://api.anthropic.com']);
        $this->get("/platform/ai/{$other->id}/models/{$model->id}/edit")->assertNotFound();
    }
}
