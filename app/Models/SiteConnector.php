<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A company's link to its own website (system plan 12, docs/CONNECTOR.md).
 * The site always starts the call and signs it with the secret. The secret is
 * encrypted with APP_KEY, hidden from arrays and JSON, and shown once when it
 * is made: screens show secret_hint (the last four characters) only.
 */
class SiteConnector extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return [
            'secret' => 'encrypted',
            'active' => 'boolean',
            'secret_set_at' => 'datetime',
            'last_contact_at' => 'datetime',
            'last_refused_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** The company's connector, made (switched off, without a secret) the first time it is needed. */
    public static function for(Tenant $company): self
    {
        return static::firstOrCreate(['tenant_id' => $company->id], ['public_id' => self::newPublicId()]);
    }

    public static function newPublicId(): string
    {
        return 'bbc_'.Str::lower(Str::random(20));
    }

    /** A new secret replaces the old one at once. Returns it so it can be shown this one time. */
    public function makeSecret(): string
    {
        $secret = 'bbs_'.Str::random(48);
        $this->secret = $secret;
        $this->secret_hint = substr($secret, -4);
        $this->secret_set_at = now();

        return $secret;
    }

    /** The secret, or null when none is saved or it can no longer be read (APP_KEY changed). */
    public function readableSecret(): ?string
    {
        try {
            $secret = $this->secret;
        } catch (DecryptException) {
            return null;
        }

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    public function hasSecret(): bool
    {
        return $this->secret_hint !== null;
    }

    /** What the screens show: off, waiting for a first call, or connected. */
    public function state(): string
    {
        return match (true) {
            ! $this->active || ! $this->hasSecret() => 'off',
            $this->last_contact_at === null => 'waiting',
            default => 'connected',
        };
    }
}
