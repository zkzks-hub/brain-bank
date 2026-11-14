<?php

namespace App\Ai\Adapters;

use App\Ai\AiRequest;
use App\Ai\AiResult;
use App\Ai\ProviderError;

/**
 * One provider's way of talking (system plan 8.2). Everything above an
 * adapter sees the same request and result shapes; a new provider type is
 * one new class.
 */
interface Adapter
{
    /** @throws ProviderError */
    public function send(AiRequest $request): AiResult;

    /**
     * The model ids the key can use. Free: no tokens are spent.
     *
     * @return list<string>
     *
     * @throws ProviderError
     */
    public function models(): array;
}
