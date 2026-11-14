<?php

namespace App\Models;

use App\Ai\Adapters\Adapter;
use App\Ai\Adapters\Anthropic;
use App\Ai\Adapters\OpenAiCompatible;
use App\Ai\ProviderError;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An AI service the platform can call (system plan 8.2, 8.5). Its key is
 * encrypted with APP_KEY, hidden from arrays and JSON, and never rendered:
 * screens show key_hint (the last four characters) only.
 */
class AiProvider extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'options' => 'array',
            'internal_knowledge' => 'boolean',
            'active' => 'boolean',
            'test_ok' => 'boolean',
            'tested_at' => 'datetime',
        ];
    }

    public function consents(): HasMany
    {
        return $this->hasMany(AiConsent::class);
    }

    public function models(): HasMany
    {
        return $this->hasMany(AiModel::class);
    }

    public function setKey(#[\SensitiveParameter] string $key): void
    {
        $this->api_key = $key;
        $this->key_hint = mb_substr($key, -4);
    }

    /**
     * After APP_KEY changed, the saved key can no longer be decrypted, and
     * comparing it with a new one would fail. Forget it so a new key can be saved.
     */
    public function forgetUnreadableKey(): void
    {
        try {
            $this->api_key;
        } catch (DecryptException) {
            $this->setRawAttributes(['api_key' => null] + $this->getAttributes(), true);
        }
    }

    public function hasKey(): bool
    {
        return $this->key_hint !== null;
    }

    public function option(string $name, mixed $default = null): mixed
    {
        return $this->options[$name] ?? $default;
    }

    /**
     * $timeout shortens the saved time limit for this adapter (a run with little time left).
     *
     * @throws ProviderError when no key is saved or it can no longer be read
     */
    public function adapter(?int $timeout = null): Adapter
    {
        try {
            $key = (string) $this->api_key;
        } catch (DecryptException) {
            throw new ProviderError('The saved key can no longer be read (the application key changed). Enter the key again.');
        }
        if ($key === '') {
            throw new ProviderError('No key is saved for this provider.');
        }

        $options = $this->options ?? [];
        if ($timeout !== null) {
            $options['timeout'] = min($timeout, (int) ($options['timeout'] ?? \App\Ai\Providers::DEFAULT_TIMEOUT));
        }

        return match ($this->kind) {
            'anthropic' => new Anthropic($this->base_url, $key, $options),
            default => new OpenAiCompatible($this->base_url, $key, $options),
        };
    }
}
