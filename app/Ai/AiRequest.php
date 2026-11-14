<?php

namespace App\Ai;

/**
 * One request to a model, in the same shape for every provider (plan 8.1, 8.3):
 * text in, text out. $effort is the provider's own setting for the chosen step
 * (from the model's effort map); null or '' sends none. $schema asks for the
 * provider's JSON mode when it has one; the caller still checks the result.
 */
final class AiRequest
{
    public function __construct(
        public readonly string $model,
        public readonly string $prompt,
        public readonly string $system = '',
        public readonly int $maxTokens = 1024,
        public readonly ?string $effort = null,
        public readonly ?array $schema = null,
    ) {}
}
