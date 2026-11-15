<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One comment in the discussion of a review card, a fact or a gap (system plan
 * 14.1; docs/WORK.md "Part 3"). App\Work\Discussions is the only writer. A
 * removed comment keeps who wrote it and when, without its text.
 */
class Comment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime'];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /** The people this comment tells. */
    public function mentioned(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'comment_mentions', 'comment_id', 'user_id')->orderBy('name');
    }

    public function isRemoved(): bool
    {
        return $this->removed_at !== null;
    }
}
