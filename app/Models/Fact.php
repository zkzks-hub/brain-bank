<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What the sources say about one attribute of one product, after the
 * cross-check (docs/KNOWLEDGE.md, part 2). Built from verified statements
 * without AI; a draft until a person reviews it.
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

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['compared' => 'array', 'changed_at' => 'datetime', 'sources' => 'integer', 'top_rank' => 'integer'];
    }

    public function factSources(): HasMany
    {
        return $this->hasMany(FactSource::class);
    }

    /** "6 m" style: the value with its unit, when there is one. */
    public function shown(): string
    {
        return $this->unit !== null && $this->unit !== '' ? $this->value.' '.$this->unit : $this->value;
    }
}
