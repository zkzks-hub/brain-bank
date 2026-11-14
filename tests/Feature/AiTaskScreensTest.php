<?php

namespace Tests\Feature;

use App\Models\ActivityEntry;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class AiTaskScreensTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'sk-screen-0123456789abcdefQRST';

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function admin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    private function model(string $name, bool $internal = false, string $url = 'https://api.deepseek.com'): AiModel
    {
        $provider = new AiProvider(['name' => $name, 'kind' => 'openai_compatible', 'base_url' => $url, 'internal_knowledge' => $internal,
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $provider->setKey(self::KEY);
        $provider->save();

        return $provider->models()->create(['model' => strtolower($name).'-1', 'label' => $name.' One', 'input_price' => 1, 'output_price' => 4,
            'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => '']]);
    }

    public function test_only_the_super_admin_reaches_routing_calls_and_consent(): void
    {
        $company = $this->company();
        $this->actingAs($this->ceo($company));
        foreach (['/platform/ai/tasks', '/platform/ai/tasks/answer', '/platform/ai/calls'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->put('/platform/ai/tasks/answer', ['effort' => 'light'])->assertNotFound();
        $this->post('/platform/ai/tasks/answer/try', ['model' => 1])->assertNotFound();
        $this->put("/platform/companies/{$company->id}/ai-consent", ['providers' => [1]])->assertNotFound();
        $this->assertSame(0, AiRoute::count());

        $this->actingAs($this->admin())->get('/platform/ai/tasks/no_such_task')->assertNotFound();
    }

    public function test_the_routing_list_shows_every_task_and_saving_a_route_is_logged(): void
    {
        $main = $this->model('DeepSeek');
        $fallback = $this->model('OpenAI', url: 'https://api.openai.com/v1');
        $this->actingAs($this->admin());

        $this->get('/platform/ai/tasks')->assertOk()->assertSee('Extract statements')->assertSee('Restate a correction')->assertSee('Internal')->assertSee('Never');
        $this->get('/platform/ai/tasks/extract_statements')->assertOk()->assertSee('DeepSeek One')->assertSee('Sample input')->assertDontSee(self::KEY);

        $this->put('/platform/ai/tasks/extract_statements', ['ai_model_id' => $main->id, 'fallback_model_id' => $fallback->id, 'effort' => 'deep', 'max_output_tokens' => 5000])
            ->assertRedirect('/platform/ai/tasks/extract_statements')->assertSessionHas('status', 'Routing saved.');
        $route = AiRoute::sole();
        $this->assertSame([$main->id, $fallback->id, 'deep', 5000], [$route->ai_model_id, $route->fallback_model_id, $route->effort, $route->max_output_tokens]);
        $entry = ActivityEntry::where('action', 'ai.route_updated')->sole();
        $this->assertSame('ai_route', $entry->subject_type);
        $this->assertSame('DeepSeek · DeepSeek One', $entry->after['main']);
        $this->assertSame('Extract statements', $entry->after['task']);

        $this->put('/platform/ai/tasks/extract_statements', ['ai_model_id' => $main->id, 'fallback_model_id' => $fallback->id, 'effort' => 'deep', 'max_output_tokens' => 5000])
            ->assertSessionHas('status', 'Nothing changed.');
        $this->assertSame(1, ActivityEntry::where('action', 'ai.route_updated')->count());
        $this->get('/platform/activity')->assertSee('changed the routing of an AI task');
    }

    public function test_routing_refuses_the_same_model_twice_a_lone_fallback_and_internal_tasks_on_open_providers(): void
    {
        $open = $this->model('DeepSeek');
        $trusted = $this->model('Trusted', true, 'https://trusted.example');
        $this->actingAs($this->admin());

        $this->put('/platform/ai/tasks/answer', ['ai_model_id' => $open->id, 'fallback_model_id' => $open->id, 'effort' => 'light'])->assertSessionHasErrors('fallback_model_id');
        $this->put('/platform/ai/tasks/answer', ['fallback_model_id' => $open->id, 'effort' => 'light'])->assertSessionHasErrors('ai_model_id');
        $this->put('/platform/ai/tasks/restate_correction', ['ai_model_id' => $open->id, 'effort' => 'light'])
            ->assertSessionHasErrors(['ai_model_id' => 'DeepSeek may not receive internal knowledge, and this task works on internal knowledge.']);
        $this->put('/platform/ai/tasks/restate_correction', ['ai_model_id' => $trusted->id, 'effort' => 'nonsense'])->assertSessionHasErrors('effort');
        $this->assertSame(0, AiRoute::count());

        $this->put('/platform/ai/tasks/restate_correction', ['ai_model_id' => $trusted->id, 'effort' => 'light'])->assertSessionHasNoErrors();
        $this->assertSame(1, AiRoute::count());
    }

    public function test_try_runs_the_sample_through_the_contract_and_shows_the_result_and_its_cost(): void
    {
        $model = $this->model('DeepSeek');
        $answer = ['answer' => 'Yes.', 'answered' => true, 'fact_ids' => ['f2'], 'missing' => null];
        Http::fake(['api.deepseek.com/*' => Http::response(['model' => 'deepseek-1', 'choices' => [['message' => ['content' => json_encode($answer)], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500]])]);
        $admin = $this->admin();
        $this->actingAs($admin);

        $this->post('/platform/ai/tasks/answer/try', ['model' => $model->id])
            ->assertRedirect('/platform/ai/tasks/answer')->assertSessionHas('status', 'DeepSeek One returned valid data.');
        $call = AiCall::sole();
        $this->assertNull($call->tenant_id);
        $this->assertSame([$admin->id, 'chosen', 'ok'], [$call->user_id, $call->route, $call->outcome]);
        $this->assertEqualsWithDelta(0.003, (float) $call->cost, 1e-9);

        $this->get('/platform/ai/tasks/answer')->assertOk()->assertSee('Result from DeepSeek One')->assertSee('&quot;answered&quot;: true', false)
            ->assertSee('$0.0030')->assertDontSee(self::KEY);
        $this->get('/platform/ai/calls')->assertOk()->assertSee('Answer a question')->assertSee('Platform')->assertSee('Try · request')->assertSee('0.0030');
        $this->get('/platform/ai/calls?outcome=error')->assertOk()->assertSee('No calls');
        $this->get('/platform/ai/tasks')->assertSee('Valid');
    }

    public function test_a_failed_try_shows_why_and_internal_tasks_are_blocked_on_open_providers(): void
    {
        $model = $this->model('DeepSeek');
        Http::fake();
        $this->actingAs($this->admin());

        $this->post('/platform/ai/tasks/restate_correction/try', ['model' => $model->id])->assertSessionHas('warning', 'DeepSeek One did not return valid data.');
        Http::assertNothingSent();
        $this->get('/platform/ai/tasks/restate_correction')->assertSee('DeepSeek may not receive internal knowledge')->assertSee('Blocked');
    }

    public function test_the_company_page_records_which_providers_may_receive_its_internal_knowledge(): void
    {
        $company = $this->company();
        $trusted = $this->model('Trusted', true, 'https://trusted.example');
        $open = $this->model('DeepSeek');
        $this->actingAs($this->admin());

        $this->get("/platform/companies/{$company->id}")->assertOk()->assertSee('AI and internal knowledge')->assertSee('Its own switch is off');

        $this->put("/platform/companies/{$company->id}/ai-consent", ['providers' => [$trusted->ai_provider_id]])->assertSessionHas('status', 'Internal knowledge choices saved.');
        $this->assertSame([$trusted->ai_provider_id], AiConsent::where('tenant_id', $company->id)->pluck('ai_provider_id')->all());
        $entry = ActivityEntry::where('action', 'ai.consent_updated')->sole();
        $this->assertSame($company->id, $entry->tenant_id);
        $this->assertSame(['None', 'Trusted'], [$entry->before['internal_providers'], $entry->after['internal_providers']]);

        $this->put("/platform/companies/{$company->id}/ai-consent", ['providers' => [$open->ai_provider_id]]);
        $this->assertSame([$open->ai_provider_id], AiConsent::where('tenant_id', $company->id)->pluck('ai_provider_id')->all());
        $this->put("/platform/companies/{$company->id}/ai-consent", ['providers' => [$open->ai_provider_id]])->assertSessionHas('status', 'Nothing changed.');
        $this->put("/platform/companies/{$company->id}/ai-consent", []);
        $this->assertSame(0, AiConsent::count());
        $this->assertSame(3, ActivityEntry::where('action', 'ai.consent_updated')->count());
    }
}
