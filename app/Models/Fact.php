<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the sources say about one attribute of one product, after the
 * cross-check (docs/KNOWLEDGE.md, part 2). Built from verified statements
 * without AI; a draft until a person reviews it on the knowledge desk
 * (App\Knowledge\FactDesk). Every change is in its history (FactEvent).
 */
class Fact extends Model
{
    public const AGREEMENTS = [
        'conflict' => 'Sources disagree',
        'agree' => 'Sources agree',
        'single' => 'One source',
        'none' => 'No source left',
    ];

    /** How the shown value was chosen. */
    public const BASES = [
        'only' => 'The only source',
        'all' => 'Every source says it',
        'rank' => 'The higher-ranked source',
        'tie' => 'Sources of the same rank disagree',
        'none' => 'No source says it any more',
    ];

    /** What a person decided (S6). "changed": the sources moved after a review, so it waits for a person again. */
    public const STATUSES = [
        'draft' => 'Not reviewed',
        'approved' => 'Approved',
        'corrected' => 'Corrected',
        'rejected' => 'Rejected',
        'changed' => 'Changed since review',
    ];

    /** A person said what is true: the value can be relied on (and, with K3, made public). */
    public const SETTLED = ['approved', 'corrected'];

    /** A person decided something about it. */
    public const REVIEWED = ['approved', 'corrected', 'rejected'];

    public const VISIBILITIES = ['internal' => 'Internal', 'public' => 'Public'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['compared' => 'array', 'changed_at' => 'datetime', 'reviewed_at' => 'datetime', 'held_internal_at' => 'datetime', 'sources' => 'integer', 'top_rank' => 'integer'];
    }

    public function factSources(): HasMany
    {
        return $this->hasMany(FactSource::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(FactEvent::class);
    }

    /** "6 m" style: what the sources say, with the unit when there is one. */
    public function shown(): string
    {
        return self::join($this->value, $this->unit);
    }

    /** What is true for the company: a person's correction, else what the sources say. */
    public function current(): string
    {
        return $this->own_value !== null ? self::join($this->own_value, $this->own_unit) : $this->shown();
    }

    public function isCorrected(): bool
    {
        return $this->own_value !== null;
    }

    public static function join(?string $value, ?string $unit): string
    {
        return $unit !== null && $unit !== '' ? $value.' '.$unit : (string) $value;
    }
}
