<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A browser a person trusted after the two-step code (App\Auth\TrustedBrowsers).
 * Only hashes of its key are kept. Forgetting a browser deletes its row, which
 * also ends the sessions it signed in (AccountGuard checks the row).
 */
#[Hidden(['selector', 'token_hash', 'previous_hash'])]
class TrustedBrowser extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rotated_at' => 'datetime', 'last_used_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeLive(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }
}
