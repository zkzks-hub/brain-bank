<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer question a person of the company asked about a product family
 * (system plan B6, switch R3; docs/KNOWLEDGE.md "Review app, part 3"). It
 * stays as a regression case for the advisor: each run answers it again from
 * what the company knows then, and the latest rating says how it went.
 */
class TestQuestion extends Model
{
    /** Not named TestCase, so it never clashes with the tests' own base class. */
    protected $table = 'test_cases';

    public const RATINGS = [
        'right' => 'Right',
        'incomplete' => 'Incomplete',
        'wrong' => 'Wrong',
    ];

    /** Ratings that make the case a gap until a later run is rated right. */
    public const NOT_RIGHT = ['wrong', 'incomplete'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rated_at' => 'datetime', 'removed_at' => 'datetime', 'runs' => 'integer'];
    }

    public function asker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asked_by');
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(TestRun::class, 'test_case_id')->orderByDesc('id');
    }

    public function lastRun(): BelongsTo
    {
        return $this->belongsTo(TestRun::class, 'last_run_id');
    }

    public function removed(): bool
    {
        return $this->removed_at !== null;
    }
}
