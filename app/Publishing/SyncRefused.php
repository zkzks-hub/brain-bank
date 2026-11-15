<?php

namespace App\Publishing;

use RuntimeException;

/** The site's request about a change batch is refused (docs/CONNECTOR.md "Change batches"): a code, an HTTP status, and words for the site's screen. */
final class SyncRefused extends RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status, public readonly ?string $detail = null)
    {
        parent::__construct($error);
    }
}
