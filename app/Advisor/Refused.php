<?php

namespace App\Advisor;

use RuntimeException;

/**
 * The advisor would not take a request from the site: a short reason code
 * for the site's widget, the HTTP status, and for rate limits the seconds to
 * wait. Never carries detail a visitor should not see.
 */
final class Refused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status, public readonly ?int $retryAfter = null)
    {
        parent::__construct($reason);
    }
}
