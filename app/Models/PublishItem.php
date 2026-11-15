<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One fact of a publish batch: added, changed or removed, with the public row before and after. */
class PublishItem extends Model
{
    public const ACTIONS = ['add' => 'Added', 'change' => 'Changed', 'remove' => 'Removed'];

    public const OUTCOMES = [
        'published' => 'Published',
        'skipped' => 'Left out: no longer allowed when it was published',
        'undone' => 'Taken back by the roll back',
        'restored' => 'Put back by the roll back',
        'left_out' => 'Not put back: no longer allowed, or no longer the company\'s value',
    ];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }
}
