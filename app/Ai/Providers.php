<?php

namespace App\Ai;

/**
 * The fixed lists behind the AI provider screens (system plan 8.2, 8.7):
 * adapter kinds, starting presets, request options and the effort scale.
 */
final class Providers
{
    /** Adapter kind => label. A new kind means one new adapter class. */
    public const KINDS = [
        'openai_compatible' => 'OpenAI-compatible',
        'anthropic' => 'Anthropic',
    ];

    /** Our own effort scale. Each model says what each step means for its provider. */
    public const EFFORT = [
        'light' => 'Light',
        'standard' => 'Standard',
        'deep' => 'Deep',
        'maximum' => 'Maximum',
    ];

    /** Options of an OpenAI-compatible service: services differ in field names. */
    public const LIMIT_FIELDS = ['max_completion_tokens', 'max_tokens'];

    public const EFFORT_FIELDS = ['reasoning_effort', ''];

    public const JSON_MODES = [
        'json_schema' => 'JSON schema',
        'json_object' => 'JSON object',
        '' => 'None',
    ];

    public const DEFAULT_TIMEOUT = 60;

    /**
     * Starting values for the "new provider" form. Checked against each
     * provider's documentation on 14 Nov 2026; every value stays editable.
     */
    public const PRESETS = [
        'openai' => [
            'label' => 'OpenAI', 'name' => 'OpenAI', 'kind' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1',
            'options' => ['limit_field' => 'max_completion_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_schema'],
            'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'high'],
        ],
        'deepseek' => [
            'label' => 'DeepSeek', 'name' => 'DeepSeek', 'kind' => 'openai_compatible', 'base_url' => 'https://api.deepseek.com',
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => 'reasoning_effort', 'json_mode' => 'json_object'],
            'effort' => ['light' => 'none', 'standard' => 'low', 'deep' => 'high', 'maximum' => 'max'],
        ],
        'anthropic' => [
            'label' => 'Anthropic (Claude)', 'name' => 'Anthropic', 'kind' => 'anthropic', 'base_url' => 'https://api.anthropic.com',
            'options' => [],
            'effort' => ['light' => 'low', 'standard' => 'medium', 'deep' => 'high', 'maximum' => 'max'],
        ],
        'other' => [
            'label' => 'Other OpenAI-compatible', 'name' => '', 'kind' => 'openai_compatible', 'base_url' => 'https://',
            'options' => ['limit_field' => 'max_tokens', 'effort_field' => '', 'json_mode' => 'json_object'],
            'effort' => ['light' => '', 'standard' => '', 'deep' => '', 'maximum' => ''],
        ],
    ];

    /** The preset that matches a saved provider, for the effort defaults of its new models. */
    public static function presetFor(string $kind, string $baseUrl): array
    {
        foreach (self::PRESETS as $preset) {
            if ($preset['kind'] === $kind && rtrim($preset['base_url'], '/') === rtrim($baseUrl, '/')) {
                return $preset;
            }
        }

        return $kind === 'anthropic' ? self::PRESETS['anthropic'] : self::PRESETS['other'];
    }
}
