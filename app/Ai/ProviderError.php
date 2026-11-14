<?php

namespace App\Ai;

use RuntimeException;

/**
 * A provider call that failed. $retryable is true for rate limits, overload,
 * time-outs and server errors, where trying again later can work; false for
 * a wrong key, a wrong model or a refused request. The message never holds
 * the key.
 */
final class ProviderError extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $status = null, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }

    public static function fromStatus(int $status, string $detail): self
    {
        $retryable = in_array($status, [408, 409, 425, 429], true) || $status >= 500;

        return new self(trim("HTTP {$status}. {$detail}"), $status, $retryable);
    }
}
