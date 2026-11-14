<?php

namespace App\Ai;

/**
 * A provider's answer in the common shape (plan 8.1 step 3).
 * $stop: done (finished), limit (cut at the output limit), refused (the
 * provider declined), other. $providerStop keeps the provider's own word.
 * $inputTokens counts every input token, $cachedTokens the part of them read
 * from the provider's cache (priced lower).
 */
final class AiResult
{
    public const STOPS = ['done', 'limit', 'refused', 'other'];

    public function __construct(
        public readonly string $text,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly string $stop,
        public readonly ?string $providerStop,
        public readonly string $model,
        public readonly int $milliseconds,
        public readonly int $cachedTokens = 0,
    ) {}
}
