<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One version of a company's policy table (docs/PUBLISHING.md): which kinds
 * of fact may be shown to customers. A proposal (draft) becomes the policy
 * when a company member with K5 signs it. App\Publishing\Policy is the only writer.
 */
class PublishPolicy extends Model
{
    public const STATUSES = [
        'draft' => 'Waiting for a signature',
        'signed' => 'Signed',
        'replaced' => 'Replaced',
        'discarded' => 'Discarded',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['rules' => 'array', 'signed_at' => 'datetime', 'version' => 'integer'];
    }

    /** @return list<string> the kinds this version lets the company show to customers */
    public function publicKinds(): array
    {
        return array_keys(array_filter((array) $this->rules, fn ($rule) => $rule === 'public'));
    }
}
