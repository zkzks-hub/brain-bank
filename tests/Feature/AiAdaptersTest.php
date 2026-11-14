<?php

namespace Tests\Feature;

use App\Ai\Adapters\Anthropic;
use App\Ai\Adapters\OpenAiCompatible;
use App\Ai\AiRequest;
use App\Ai\ProviderError;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The two adapters against recorded request and reply shapes (no network). */
class AiAdaptersTest extends TestCase
{
    private function schema(): array
    {
        return ['type' => 'object', 'properties' => ['answer' => ['type' => 'string']], 'required' => ['answer'], 'additionalProperties' => false];
    }

    public function test_openai_compatible_sends_the_providers_field_names_and_reads_the_reply(): void
    {
        Http::fake(['api.openai.com/v1/chat/completions' => Http::response([
            'model' => 'gpt-5.5-2026-10-01',
            'choices' => [['message' => ['role' => 'assistant', 'content' => '{"answer":"42"}'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 9, 'prompt_tokens_details' => ['cached_tokens' => 100]],
        ])]);

        $adapter = new OpenAiCompatible('https://api.openai.com/v1', 'sk-openai', ['limit_field' => 'max_completion_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_schema']);
        $result = $adapter->send(new AiRequest('gpt-5.5', 'What is six times seven?', 'Reply in JSON.', 500, 'medium', $this->schema()));

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer sk-openai')
                && $body['messages'] === [['role' => 'system', 'content' => 'Reply in JSON.'], ['role' => 'user', 'content' => 'What is six times seven?']]
                && $body['max_completion_tokens'] === 500 && ! isset($body['max_tokens'])
                && $body['reasoning_effort'] === 'medium'
                && $body['response_format']['type'] === 'json_schema'
                && $body['response_format']['json_schema']['schema'] === $this->schema();
        });
        $this->assertSame('{"answer":"42"}', $result->text);
        $this->assertSame([120, 9, 100, 'done', 'stop', 'gpt-5.5-2026-10-01'],
            [$result->inputTokens, $result->outputTokens, $result->cachedTokens, $result->stop, $result->providerStop, $result->model]);
    }

    public function test_deepseek_style_options_use_max_tokens_and_json_object(): void
    {
        Http::fake(['api.deepseek.com/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'cut'], 'finish_reason' => 'length']],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 64, 'prompt_cache_hit_tokens' => 4],
        ])]);

        $adapter = new OpenAiCompatible('https://api.deepseek.com', 'sk-ds', ['limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object']);
        $result = $adapter->send(new AiRequest('deepseek-flash', 'Answer in JSON.', maxTokens: 64, effort: null, schema: $this->schema()));

        Http::assertSent(fn (Request $request) => $request->data()['max_tokens'] === 64
            && ! array_key_exists('reasoning_effort', $request->data())
            && $request->data()['response_format'] === ['type' => 'json_object']
            && count($request->data()['messages']) === 1);
        $this->assertSame(['limit', 'deepseek-flash', 4], [$result->stop, $result->model, $result->cachedTokens]);
    }

    public function test_anthropic_sends_effort_and_format_in_output_config_and_no_sampling_fields(): void
    {
        Http::fake(['api.anthropic.com/v1/messages' => Http::response([
            'model' => 'claude-opus-5-5',
            'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => '{"answer":'], ['type' => 'text', 'text' => '"42"}']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 20, 'cache_creation_input_tokens' => 5, 'cache_read_input_tokens' => 100, 'output_tokens' => 12],
        ])]);

        $adapter = new Anthropic('https://api.anthropic.com', 'sk-ant-secret', []);
        $result = $adapter->send(new AiRequest('claude-opus-5-5', 'What is six times seven?', 'Reply in JSON.', 800, 'high', $this->schema()));

        Http::assertSent(function (Request $request) {
            $body = $request->data();

            return $request->hasHeader('x-api-key', 'sk-ant-secret')
                && $request->hasHeader('anthropic-version', '2026-10-21')
                && $body['system'] === 'Reply in JSON.'
                && $body['max_tokens'] === 800
                && $body['messages'] === [['role' => 'user', 'content' => 'What is six times seven?']]
                && $body['output_config'] === ['effort' => 'high', 'format' => ['type' => 'json_schema', 'schema' => $this->schema()]]
                && ! array_intersect(['temperature', 'top_p', 'top_k', 'thinking'], array_keys($body));
        });
        $this->assertSame('{"answer":"42"}', $result->text);
        $this->assertSame([125, 12, 100, 'done'], [$result->inputTokens, $result->outputTokens, $result->cachedTokens, $result->stop]);
    }

    public function test_anthropic_without_effort_or_schema_sends_no_output_config_and_maps_refusals(): void
    {
        Http::fake(['*' => Http::response(['content' => [], 'stop_reason' => 'refusal', 'usage' => ['input_tokens' => 3, 'output_tokens' => 0]])]);

        $result = (new Anthropic('https://api.anthropic.com/', 'k', []))->send(new AiRequest('claude-sonnet-5-5', 'Hi'));

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.anthropic.com/v1/messages'
            && ! array_key_exists('output_config', $request->data()) && ! array_key_exists('system', $request->data()));
        $this->assertSame(['', 'refused', 'refusal'], [$result->text, $result->stop, $result->providerStop]);
    }

    public function test_errors_say_whether_trying_again_can_help_and_never_carry_the_key(): void
    {
        $adapter = new OpenAiCompatible('https://api.example.com/v1', 'sk-live-ABCDEFGH12345678', ['limit_field' => 'max_tokens']);
        $cases = [
            [429, ['error' => ['message' => 'Rate limit reached']], true],
            [529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']], true],
            [500, 'Internal error', true],
            [400, ['error' => ['message' => 'Unknown model']], false],
            [401, ['error' => ['message' => 'Incorrect API key provided: sk-live-ABCDEFGH12345678']], false],
        ];
        $sequence = Http::sequence();
        foreach ($cases as [$status, $body]) {
            $sequence->push($body, $status);
        }
        Http::fake(['*' => $sequence->pushFailedConnection()]);

        foreach ($cases as [$status, $body, $retryable]) {
            try {
                $adapter->send(new AiRequest('m', 'p'));
                $this->fail("HTTP {$status} should throw");
            } catch (ProviderError $e) {
                $this->assertSame($status, $e->status);
                $this->assertSame($retryable, $e->retryable, "HTTP {$status}");
                $this->assertStringNotContainsString('ABCDEFGH', $e->getMessage());
            }
        }

        try {
            $adapter->models();
            $this->fail('a failed connection should throw');
        } catch (ProviderError $e) {
            $this->assertTrue($e->retryable);
            $this->assertNull($e->status);
        }
    }

    public function test_model_lists_are_read_from_both_kinds_and_anthropic_pages_through_them(): void
    {
        Http::fake([
            'api.openai.com/v1/models' => Http::response(['object' => 'list', 'data' => [['id' => 'a'], ['id' => 'b'], ['nope' => 1]]]),
            'api.anthropic.com/v1/models?limit=1000' => Http::response(['data' => [['id' => 'claude-opus-5-5']], 'has_more' => true, 'last_id' => 'claude-opus-5-5']),
            'api.anthropic.com/v1/models?limit=1000&after_id=claude-opus-5-5' => Http::response(['data' => [['id' => 'claude-haiku-5-5']], 'has_more' => false]),
        ]);

        $this->assertSame(['a', 'b'], (new OpenAiCompatible('https://api.openai.com/v1', 'k'))->models());
        $this->assertSame(['claude-opus-5-5', 'claude-haiku-5-5'], (new Anthropic('https://api.anthropic.com', 'k'))->models());
    }
}
