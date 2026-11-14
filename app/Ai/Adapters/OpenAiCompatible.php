<?php

namespace App\Ai\Adapters;

use App\Ai\AiRequest;
use App\Ai\AiResult;

/**
 * Chat Completions, the request format OpenAI, DeepSeek and many other
 * services share. They differ in a few field names, set per provider:
 * limit_field (max_completion_tokens or max_tokens), effort_field
 * (reasoning_effort or none) and json_mode (json_schema, json_object or none).
 */
final class OpenAiCompatible extends HttpAdapter
{
    protected function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->apiKey];
    }

    public function send(AiRequest $request): AiResult
    {
        $messages = [];
        if ($request->system !== '') {
            $messages[] = ['role' => 'system', 'content' => $request->system];
        }
        $messages[] = ['role' => 'user', 'content' => $request->prompt];

        $body = [
            'model' => $request->model,
            'messages' => $messages,
            ($this->options['limit_field'] ?? 'max_tokens') => $request->maxTokens,
        ];
        if (($field = $this->options['effort_field'] ?? '') !== '' && (string) $request->effort !== '') {
            $body[$field] = $request->effort;
        }
        if ($request->schema !== null) {
            $body += match ($this->options['json_mode'] ?? '') {
                'json_schema' => ['response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'result', 'schema' => $request->schema]]],
                'json_object' => ['response_format' => ['type' => 'json_object']],
                default => [],
            };
        }

        $started = hrtime(true);
        $data = $this->call('post', 'chat/completions', $body);
        $choice = $data['choices'][0] ?? [];
        $usage = $data['usage'] ?? [];
        $finish = $choice['finish_reason'] ?? null;

        return new AiResult(
            text: (string) ($choice['message']['content'] ?? ''),
            inputTokens: (int) ($usage['prompt_tokens'] ?? 0),
            outputTokens: (int) ($usage['completion_tokens'] ?? 0),
            stop: match ($finish) {
                'stop' => 'done',
                'length' => 'limit',
                'content_filter' => 'refused',
                default => 'other',
            },
            providerStop: $finish,
            model: (string) ($data['model'] ?? $request->model),
            milliseconds: self::elapsed($started),
            cachedTokens: (int) ($usage['prompt_tokens_details']['cached_tokens'] ?? $usage['prompt_cache_hit_tokens'] ?? 0),
        );
    }

    public function models(): array
    {
        $data = $this->call('get', 'models');

        return array_values(array_filter(array_map(fn ($row) => is_array($row) ? ($row['id'] ?? null) : null, $data['data'] ?? []), 'is_string'));
    }
}
