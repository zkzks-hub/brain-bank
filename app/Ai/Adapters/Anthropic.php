<?php

namespace App\Ai\Adapters;

use App\Ai\AiRequest;
use App\Ai\AiResult;

/**
 * Claude, through Anthropic's Messages API. Effort is output_config.effort
 * (low, medium, high, xhigh, max); JSON is output_config.format. No sampling
 * fields are sent: API version 2026-10-21 refuses them.
 */
final class Anthropic extends HttpAdapter
{
    public const API_VERSION = '2026-10-21';

    protected function headers(): array
    {
        return ['x-api-key' => $this->apiKey, 'anthropic-version' => self::API_VERSION];
    }

    public function send(AiRequest $request): AiResult
    {
        $body = [
            'model' => $request->model,
            'max_tokens' => $request->maxTokens,
            'messages' => [['role' => 'user', 'content' => $request->prompt]],
        ];
        if ($request->system !== '') {
            $body['system'] = $request->system;
        }
        $output = [];
        if ((string) $request->effort !== '') {
            $output['effort'] = $request->effort;
        }
        if ($request->schema !== null) {
            $output['format'] = ['type' => 'json_schema', 'schema' => $request->schema];
        }
        if ($output) {
            $body['output_config'] = $output;
        }

        $started = hrtime(true);
        $data = $this->call('post', 'v1/messages', $body);
        $usage = $data['usage'] ?? [];
        $text = '';
        foreach ($data['content'] ?? [] as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        $cached = (int) ($usage['cache_read_input_tokens'] ?? 0);
        $stop = $data['stop_reason'] ?? null;

        return new AiResult(
            text: $text,
            inputTokens: (int) ($usage['input_tokens'] ?? 0) + (int) ($usage['cache_creation_input_tokens'] ?? 0) + $cached,
            outputTokens: (int) ($usage['output_tokens'] ?? 0),
            stop: match ($stop) {
                'end_turn', 'stop_sequence' => 'done',
                'max_tokens', 'model_context_window_exceeded' => 'limit',
                'refusal' => 'refused',
                default => 'other',
            },
            providerStop: $stop,
            model: (string) ($data['model'] ?? $request->model),
            milliseconds: self::elapsed($started),
            cachedTokens: $cached,
        );
    }

    public function models(): array
    {
        $ids = [];
        $query = ['limit' => 1000];
        for ($page = 0; $page < 5; $page++) {
            $data = $this->call('get', 'v1/models', $query);
            foreach ($data['data'] ?? [] as $row) {
                if (is_array($row) && is_string($row['id'] ?? null)) {
                    $ids[] = $row['id'];
                }
            }
            if (! ($data['has_more'] ?? false) || ! is_string($data['last_id'] ?? null)) {
                break;
            }
            $query['after_id'] = $data['last_id'];
        }

        return $ids;
    }
}
