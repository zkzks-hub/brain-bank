<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A model of one provider, with its prices (US dollars per million tokens,
 * typed in from the provider's price page) and what each step of our effort
 * scale means for it (system plan 8.7).
 */
class AiModel extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'effort' => 'array',
            'active' => 'boolean',
            'input_price' => 'decimal:4',
            'cached_input_price' => 'decimal:4',
            'output_price' => 'decimal:4',
            'max_output_tokens' => 'integer',
        ];
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(AiProvider::class, 'ai_provider_id');
    }

    /**
     * US dollars for one call: input not read from the cache at the input
     * price, cached input at the cached price (the input price when none is set),
     * output at the output price. Prices are per million tokens.
     */
    public function cost(int $inputTokens, int $cachedTokens, int $outputTokens): float
    {
        $cached = max(0, min($cachedTokens, $inputTokens));
        $input = (float) $this->input_price;
        $cachedPrice = $this->cached_input_price === null ? $input : (float) $this->cached_input_price;

        return round((($inputTokens - $cached) * $input + $cached * $cachedPrice + $outputTokens * (float) $this->output_price) / 1_000_000, 6);
    }

    /** The provider's setting for a step of the scale, or null for none. */
    public function effortFor(string $step): ?string
    {
        $value = (string) ($this->effort[$step] ?? '');

        return $value === '' ? null : $value;
    }
}
