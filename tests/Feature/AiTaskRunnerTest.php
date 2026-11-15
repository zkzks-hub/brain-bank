<?php

namespace Tests\Feature;

use App\Ai\Schema;
use App\Ai\TaskRunner;
use App\Ai\Tasks;
use App\Models\AiCall;
use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Models\AiRoute;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Tests\TestCase;

class AiTaskRunnerTest extends TestCase
{
    use RefreshDatabase;

    private const ANSWER = ['answer' => 'Yes. It works from -40 °C.', 'answered' => true, 'fact_ids' => ['f2'], 'missing' => null];

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function model(string $provider, array $providerFields = [], array $modelFields = []): AiModel
    {
        $kind = $provider === 'Anthropic' ? 'anthropic' : 'openai_compatible';
        $url = ['OpenAI' => 'https://api.openai.com/v1', 'DeepSeek' => 'https://api.deepseek.com', 'Anthropic' => 'https://api.anthropic.com'][$provider];
        $p = new AiProvider($providerFields + ['name' => $provider, 'kind' => $kind, 'base_url' => $url,
            'options' => $kind === 'anthropic' ? ['timeout' => 60] : ['limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object', 'timeout' => 60]]);
        $p->setKey('sk-'.strtolower($provider).'-secret-key-1234');
        $p->save();

        return $p->models()->create($modelFields + ['model' => strtolower($provider).'-model', 'label' => $provider.' model',
            'input_price' => 2, 'cached_input_price' => 0.5, 'output_price' => 10, 'max_output_tokens' => 8000,
            'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max']]);
    }

    private function route(string $task, ?AiModel $main, ?AiModel $fallback = null, array $fields = []): AiRoute
    {
        return AiRoute::create($fields + ['task' => $task, 'ai_model_id' => $main?->id, 'fallback_model_id' => $fallback?->id, 'effort' => 'standard']);
    }

    private static function chat(string $text, string $finish = 'stop', array $usage = ['prompt_tokens' => 1000, 'completion_tokens' => 200]): array
    {
        return ['model' => 'served-model', 'choices' => [['message' => ['content' => $text], 'finish_reason' => $finish]], 'usage' => $usage];
    }

    private function inputs(): array
    {
        return Tasks::sample('answer');
    }

    public function test_a_task_returns_checked_data_and_one_ledger_row_with_its_cost(): void
    {
        $model = $this->model('OpenAI');
        $this->route('answer', $model);
        Http::fake(['api.openai.com/*' => Http::response(self::chat("```json\n".json_encode(self::ANSWER)."\n```", usage: [
            'prompt_tokens' => 1000, 'completion_tokens' => 200, 'prompt_tokens_details' => ['cached_tokens' => 400],
        ]))]);
        $company = $this->company();

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), $company);

        $this->assertTrue($run->ok, (string) $run->error);
        $this->assertSame(self::ANSWER, $run->data);
        $call = AiCall::sole();
        $this->assertSame($company->id, $call->tenant_id);
        $this->assertSame(['answer', 'v1', 'main', 'first', 'ok', 'served-model', 'standard'], [$call->task, $call->prompt_version, $call->route, $call->step, $call->outcome, $call->model, $call->effort]);
        $this->assertSame([1000, 400, 200], [$call->input_tokens, $call->cached_tokens, $call->output_tokens]);
        // 600 input at $2, 400 cached at $0.50, 200 output at $10, per million.
        $this->assertEqualsWithDelta(0.0034, (float) $call->cost, 0.0000001);
        $this->assertEqualsWithDelta(0.0034, $run->cost(), 0.0000001);

        Http::assertSent(function (Request $request) {
            $prompt = $request['messages'][1]['content'];

            return $request['model'] === 'openai-model' && $request['reasoning_effort'] === 'medium' && $request['max_tokens'] === 3000
                && $request['response_format'] === ['type' => 'json_object']
                && str_contains($prompt, 'Canadian winter') && str_contains($prompt, 'JSON schema')
                && str_contains($request['messages'][0]['content'], 'only the facts');
        });
    }

    public function test_a_wrong_answer_gets_one_repair_request_with_what_was_wrong(): void
    {
        $this->route('answer', $this->model('OpenAI'));
        Http::fake(['*' => Http::sequence()
            ->push(self::chat('{"answer": "Yes", "answered": "yes"}'))
            ->push(self::chat(json_encode(self::ANSWER)))]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null);

        $this->assertTrue($run->ok);
        $this->assertSame([['first', 'invalid'], ['repair', 'ok']], AiCall::orderBy('attempt')->get()->map(fn ($c) => [$c->step, $c->outcome])->all());
        $this->assertStringContainsString('answer.answered must be boolean', AiCall::where('step', 'first')->value('error'));
        Http::assertSentCount(2);
        $repair = Http::recorded()[1][0];
        $this->assertStringContainsString('could not be used', $repair['messages'][1]['content']);
        $this->assertStringContainsString('answer.fact_ids is missing', $repair['messages'][1]['content']);
        $this->assertCount(1, array_unique(AiCall::pluck('run')->all()));
    }

    public function test_a_failed_repair_goes_to_the_fallback_on_another_provider(): void
    {
        $this->route('answer', $this->model('DeepSeek'), $this->model('Anthropic'));
        Http::fake([
            'api.deepseek.com/*' => Http::response(self::chat('Sorry, here is prose and no JSON.')),
            'api.anthropic.com/*' => Http::response(['model' => 'claude-x', 'content' => [['type' => 'text', 'text' => json_encode(self::ANSWER)]],
                'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 900, 'output_tokens' => 100]]),
        ]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null);

        $this->assertTrue($run->ok);
        $this->assertSame([['main', 'first', 'invalid'], ['main', 'repair', 'invalid'], ['fallback', 'first', 'ok']],
            AiCall::orderBy('attempt')->get()->map(fn ($c) => [$c->route, $c->step, $c->outcome])->all());
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'anthropic') && $r['output_config']['effort'] === 'medium'
            && $r['output_config']['format']['type'] === 'json_schema' && ! str_contains(json_encode($r['output_config']), 'maxLength'));
    }

    public function test_errors_that_can_pass_are_retried_with_backoff_then_the_fallback_runs(): void
    {
        $this->route('answer', $this->model('OpenAI'), $this->model('DeepSeek'));
        Http::fake([
            'api.openai.com/*' => Http::response(['error' => ['message' => 'Rate limit']], 429),
            'api.deepseek.com/*' => Http::sequence()->push(['error' => ['message' => 'Overloaded']], 503)->push(self::chat(json_encode(self::ANSWER))),
        ]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null);

        $this->assertTrue($run->ok);
        $this->assertSame([['main', 'first', 'error'], ['main', 'retry', 'error'], ['main', 'retry', 'error'], ['fallback', 'first', 'error'], ['fallback', 'retry', 'ok']],
            AiCall::orderBy('attempt')->get()->map(fn ($c) => [$c->route, $c->step, $c->outcome])->all());
        Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(6)->seconds(), Sleep::for(2)->seconds()]);
        $this->assertStringContainsString('429', AiCall::where('attempt', 1)->value('error'));
    }

    public function test_a_final_error_is_not_retried_and_a_run_ends_cleanly_when_every_model_fails(): void
    {
        $this->route('answer', $this->model('OpenAI'));
        Http::fake(['*' => Http::response(['error' => ['message' => 'Invalid key sk-openai-secret-key-1234']], 401)]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null);

        $this->assertFalse($run->ok);
        $this->assertNull($run->data);
        $this->assertStringContainsString('The task failed.', $run->error);
        $this->assertStringContainsString('401', $run->error);
        $this->assertStringNotContainsString('secret-key', $run->error.AiCall::value('error'));
        Http::assertSentCount(1);
        Sleep::assertNeverSlept();
    }

    public function test_a_refusal_or_a_cut_off_answer_skips_the_repair_and_uses_the_fallback(): void
    {
        $this->route('answer', $this->model('OpenAI'), $this->model('DeepSeek'));
        Http::fake([
            'api.openai.com/*' => Http::response(self::chat('', 'content_filter')),
            'api.deepseek.com/*' => Http::response(self::chat('{"answer": "Yes, it', 'length')),
        ]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null);

        $this->assertFalse($run->ok);
        $this->assertSame(['refused', 'limit'], AiCall::orderBy('attempt')->pluck('outcome')->all());
        $this->assertStringContainsString('declined', $run->error);
        $this->assertStringContainsString('cut off', $run->error);
    }

    public function test_internal_work_goes_only_to_providers_with_the_switch_on_and_the_companys_consent(): void
    {
        $open = $this->model('DeepSeek');
        $trusted = $this->model('Anthropic', ['internal_knowledge' => true]);
        $company = $this->company();
        $this->route('restate_correction', $open, $trusted);
        Http::fake(['api.anthropic.com/*' => Http::response(['model' => 'c', 'content' => [['type' => 'text', 'text' => '{"statement": "Read range is up to 5 m on metal.", "changed": true, "note": null}']],
            'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]])]);

        // No consent from the company: nothing is sent at all.
        $run = app(TaskRunner::class)->run('restate_correction', Tasks::sample('restate_correction'), $company);
        $this->assertFalse($run->ok);
        $this->assertStringContainsString('DeepSeek may not receive internal knowledge', $run->error);
        $this->assertStringContainsString('has not allowed Anthropic', $run->error);
        Http::assertNothingSent();
        $this->assertSame('blocked', AiCall::sole()->outcome);

        // With consent, the main model is still skipped (its switch is off) and the fallback takes it.
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $trusted->ai_provider_id]);
        AiConsent::create(['tenant_id' => $company->id, 'ai_provider_id' => $open->ai_provider_id]);
        $run = app(TaskRunner::class)->run('restate_correction', Tasks::sample('restate_correction'), $company);
        $this->assertTrue($run->ok);
        $this->assertSame('fallback', $run->last()->route);
        Http::assertSentCount(1);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'deepseek'));

        // Another company that gave no consent stays blocked.
        $other = $this->company('Other Co');
        $this->assertFalse(app(TaskRunner::class)->run('restate_correction', Tasks::sample('restate_correction'), $other)->ok);
        Http::assertSentCount(1);
    }

    public function test_a_public_task_can_be_marked_internal_for_one_run_but_not_the_other_way(): void
    {
        $this->route('answer', $this->model('OpenAI'));
        Http::fake(['*' => Http::response(self::chat(json_encode(self::ANSWER)))]);

        $this->assertFalse(app(TaskRunner::class)->run('answer', $this->inputs(), null, internal: true)->ok);
        Http::assertNothingSent();
        $this->assertTrue(app(TaskRunner::class)->run('answer', $this->inputs(), null)->ok);
    }

    public function test_switched_off_models_providers_without_keys_and_unrouted_tasks_are_blocked(): void
    {
        $this->assertStringContainsString('No model is routed', app(TaskRunner::class)->run('answer', $this->inputs(), null)->error);

        $model = $this->model('OpenAI', modelFields: ['active' => false]);
        $route = $this->route('answer', $model);
        $this->assertStringContainsString('switched off', app(TaskRunner::class)->run('answer', $this->inputs(), null)->error);

        $keyless = AiProvider::create(['name' => 'Keyless', 'kind' => 'openai_compatible', 'base_url' => 'https://example.test']);
        $route->update(['ai_model_id' => $keyless->models()->create(['model' => 'k', 'label' => 'K', 'effort' => []])->id]);
        $this->assertStringContainsString('no key saved', app(TaskRunner::class)->run('answer', $this->inputs(), null)->error);
        $this->assertSame(['blocked'], AiCall::distinct()->pluck('outcome')->all());
    }

    public function test_the_route_sets_effort_and_the_output_limit_within_the_models_own_limit(): void
    {
        $this->route('answer', $this->model('OpenAI', modelFields: ['max_output_tokens' => 500]), fields: ['effort' => 'deep', 'max_output_tokens' => 900]);
        Http::fake(['*' => Http::response(self::chat(json_encode(self::ANSWER)))]);

        app(TaskRunner::class)->run('answer', $this->inputs(), null);
        app(TaskRunner::class)->run('answer', $this->inputs(), null, effort: 'light');

        $sent = Http::recorded();
        $this->assertSame([500, 'high'], [$sent[0][0]['max_tokens'], $sent[0][0]['reasoning_effort']]);
        $this->assertSame('low', $sent[1][0]['reasoning_effort']);
        $this->assertSame(['deep', 'light'], AiCall::orderBy('id')->pluck('effort')->all());
    }

    public function test_a_run_stops_trying_when_its_time_is_used_up(): void
    {
        $this->route('answer', $this->model('OpenAI'), $this->model('DeepSeek'));
        Http::fake(['*' => Http::response(self::chat(json_encode(self::ANSWER)))]);

        $run = app(TaskRunner::class)->run('answer', $this->inputs(), null, budget: 3);

        $this->assertFalse($run->ok);
        $this->assertStringContainsString('time for this run ran out', $run->error);
        Http::assertNothingSent();
    }

    public function test_the_ledger_is_append_only(): void
    {
        $this->route('answer', null);
        app(TaskRunner::class)->run('answer', $this->inputs(), null);
        $call = AiCall::sole();

        $this->expectException(\LogicException::class);
        $call->update(['outcome' => 'ok']);
    }

    public function test_every_task_has_its_prompt_files_and_a_sample_that_fits_its_inputs(): void
    {
        foreach (Tasks::ALL as $name => $task) {
            $prompt = Tasks::prompt($name, Tasks::sample($name));
            $this->assertStringNotContainsString('{{', $prompt, $name);
            $this->assertNotSame('', Tasks::system($name));
            $schema = Tasks::schema($name);
            $this->assertFalse($schema['additionalProperties'], $name);
            $this->assertSame(array_keys($schema['properties']), $schema['required'], $name);
        }
        $this->expectException(InvalidArgumentException::class);
        Tasks::prompt('answer', ['question' => 'Only one input']);
    }

    public function test_inputs_are_filled_in_once_so_text_in_an_input_is_never_replaced(): void
    {
        $prompt = Tasks::prompt('answer', ['question' => 'What is {{facts}}?', 'facts' => [['id' => 'f1', 'text' => 'x']]]);

        $this->assertStringContainsString('What is {{facts}}?', $prompt);
    }

    public function test_the_schema_check_reads_fenced_json_and_names_each_problem(): void
    {
        $schema = Tasks::schema('extract_statements');

        $this->assertSame(['statements' => []], Schema::decode("Here you go:\n```json\n{\"statements\": []}\n```"));
        $this->assertNull(Schema::decode('[1, 2]'));
        $this->assertNull(Schema::decode('no json'));
        $this->assertSame([], Schema::errors(['statements' => [['kind' => 'spec', 'attribute' => 'Chip', 'value' => 'M730', 'unit' => null, 'quote' => 'Chip: Impinj M730']]], $schema));

        $errors = Schema::errors(['statements' => [['attribute' => '', 'value' => 5, 'quote' => 'q', 'extra' => 1]], 'more' => true], $schema);
        $this->assertContains('answer.statements[0].attribute is shorter than 1 characters.', $errors);
        $this->assertContains('answer.statements[0].value must be string, not a number.', $errors);
        $this->assertContains('answer.statements[0].unit is missing.', $errors);
        $this->assertContains('answer.statements[0].extra is not expected.', $errors);
        $this->assertContains('answer.more is not expected.', $errors);
        $this->assertContains('answer.kind must be one of: "choose_when", "avoid_when".', Schema::errors('x', ['enum' => ['choose_when', 'avoid_when']], 'answer.kind'));

        $sent = Schema::forProvider($schema);
        $this->assertStringNotContainsString('Length', json_encode($sent));
        $this->assertStringNotContainsString('maxItems', json_encode($sent));
        $this->assertFalse($sent['properties']['statements']['items']['additionalProperties']);
    }
}
