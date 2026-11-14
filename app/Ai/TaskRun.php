<?php

namespace App\Ai;

use App\Models\AiCall;

/**
 * How one run(task, inputs) ended. $data is the checked answer when $ok;
 * otherwise $error says why, in words fit for a screen. $calls are the
 * ledger rows of the run, in order. $capped: it failed and a monthly cap
 * stopped at least one request, so the caller can offer its fallback (the
 * advisor shows the contact form).
 */
final class TaskRun
{
    /** @param  list<AiCall>  $calls */
    public function __construct(
        public readonly string $run,
        public readonly string $task,
        public readonly bool $ok,
        public readonly ?array $data,
        public readonly ?string $error,
        public readonly array $calls,
        public readonly bool $capped = false,
    ) {}

    public function cost(): float
    {
        return round(array_sum(array_map(fn (AiCall $call) => (float) $call->cost, $this->calls)), 6);
    }

    /** The row that produced the answer (or the last one tried). */
    public function last(): ?AiCall
    {
        return $this->calls === [] ? null : $this->calls[array_key_last($this->calls)];
    }
}
