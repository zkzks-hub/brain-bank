<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a fact's history (S6, docs/KNOWLEDGE.md "Knowledge desk"):
 * what the cross-check found or changed, or what a person decided. Never
 * edited; a bulk approval shares one batch id.
 */
class FactEvent extends Model
{
    public const UPDATED_AT = null;

    /** Action => how the history names it. */
    public const ACTIONS = [
        'found' => 'Found in the sources',
        'sources_changed' => 'The sources changed',
        'sources_gone' => 'No source says it any more',
        'approved' => 'Approved',
        'bulk_approved' => 'Approved with other manufacturer specs',
        'bulk_undone' => 'Bulk approval undone',
        'corrected' => 'Corrected',
        'rejected' => 'Rejected',
        'back_to_draft' => 'Sent back for review',
        'made_public' => 'Made public',
        'made_internal' => 'Kept internal',
        'held_internal' => 'A reviewer asked to keep it internal',
        'review_undone' => 'A review decision was undone',
    ];

    /** Fields the history shows before and after, with their labels. */
    public const FIELDS = [
        'value' => 'The sources say', 'own' => 'Corrected to', 'agreement' => 'Agreement', 'sources' => 'Sources',
        'status' => 'Review', 'visibility' => 'Visibility',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::ACTIONS[$this->action] ?? $this->action;
    }

    /**
     * The fields that differ, as label => [before, after], readable.
     *
     * @return array<string, array{0: ?string, 1: ?string}>
     */
    public function differences(): array
    {
        $before = $this->before ?? [];
        $after = $this->after ?? [];
        $out = [];
        foreach (self::FIELDS as $field => $label) {
            if (! array_key_exists($field, $after) && ! array_key_exists($field, $before)) {
                continue;
            }
            $old = self::readable($field, $before[$field] ?? null);
            $new = self::readable($field, $after[$field] ?? null);
            if ($old !== $new || ! array_key_exists($field, $before)) {
                $out[$label] = [array_key_exists($field, $before) ? $old : null, $new];
            }
        }

        return $out;
    }

    private static function readable(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($field) {
            'agreement' => Fact::AGREEMENTS[$value] ?? (string) $value,
            'status' => Fact::STATUSES[$value] ?? (string) $value,
            'visibility' => Fact::VISIBILITIES[$value] ?? (string) $value,
            default => (string) $value,
        };
    }
}
