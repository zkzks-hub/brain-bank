<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One of the company's attribute names that means the same as another
 * ("Max. tag read" is "Read range"), used by the cross-check
 * (App\Knowledge\Attributes, docs/KNOWLEDGE.md part 2).
 */
class AttributeSynonym extends Model
{
    /** Names a company may add. */
    public const LIMIT = 500;

    protected $guarded = ['id'];

    /** @return array<string, string> alias key => key */
    public static function map(int $tenant): array
    {
        return static::query()->where('tenant_id', $tenant)->pluck('target_key', 'alias_key')->all();
    }
}
