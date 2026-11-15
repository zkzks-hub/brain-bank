<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One visitor's conversation with the public advisor on the company's site
 * (docs/ADVISOR.md). Lives in the public database. The site knows it only by
 * public_id; visitor is a keyed hash of the id the site sends.
 */
class AdvisorConversation extends Model
{
    /** A conversation with no message for this long is over; the site starts a new one. */
    public const IDLE_MINUTES = 120;

    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $connection = 'public';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'families' => 'array', 'need' => 'array', 'products' => 'array', 'turns' => 'integer', 'unanswered_streak' => 'integer',
            'handoff_at' => 'datetime', 'lead_at' => 'datetime', 'started_at' => 'datetime', 'last_at' => 'datetime', 'cost' => 'float',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(AdvisorMessage::class, 'conversation_id');
    }

    public function idle(): bool
    {
        return $this->last_at !== null && $this->last_at->lt(now()->subMinutes(self::IDLE_MINUTES));
    }
}
