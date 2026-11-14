<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * An invitation to join a company with a level (system plan 5.7).
 * The link carries a random token; only its sha256 is stored, so the link in
 * the email (and the one shown once to the Super Admin) is the only copy.
 * Single use, valid for 72 hours. Sending it again replaces the token, so the
 * old link stops working.
 */
class Invitation extends Model
{
    public const VALID_HOURS = 72;

    protected $guarded = ['id', 'token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    /** Not used and not cancelled (it may still have expired). */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('accepted_at')->whereNull('cancelled_at');
    }

    public function usable(): bool
    {
        return $this->accepted_at === null && $this->cancelled_at === null && $this->expires_at->isFuture();
    }

    /** Give the invitation a new token and a fresh 72 hours. Returns the token for the link. */
    public function issueToken(): string
    {
        $token = Str::random(48);
        $this->forceFill(['token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(self::VALID_HOURS)]);

        return $token;
    }

    public static function findByToken(string $token): ?self
    {
        return strlen($token) === 48 ? static::where('token_hash', hash('sha256', $token))->first() : null;
    }

    public static function link(string $token): string
    {
        return route('invitation.show', $token);
    }
}
