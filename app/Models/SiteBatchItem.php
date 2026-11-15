<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One product of a change batch (docs/SITE-SYNC.md): set (its whole list of
 * public facts) or clear, what the site showed before, and what the site was
 * sent when applying (sent) and when undoing (restore).
 */
class SiteBatchItem extends Model
{
    public const ACTIONS = ['set' => 'Updated', 'clear' => 'Cleared'];

    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['facts' => 'array', 'before' => 'array', 'sent' => 'array', 'restore' => 'array',
            'sent_at' => 'datetime', 'restore_at' => 'datetime', 'site_id' => 'integer'];
    }
}
