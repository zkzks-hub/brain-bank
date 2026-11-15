<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The plain text of one stored file, made once per content and company (docs/KNOWLEDGE.md). */
class SourceText extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['chars' => 'integer', 'pages' => 'integer', 'cut' => 'boolean'];
    }
}
