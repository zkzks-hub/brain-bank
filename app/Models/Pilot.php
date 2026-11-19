<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A pilot of the review work on one family (S12; docs/PILOT.md): a few people,
 * a few weeks, and the targets that decide whether the next families follow.
 * Its state comes from its dates in the company's time zone.
 */
class Pilot extends Model
{
    public const STATES = [
        'planned' => 'Planned',
        'running' => 'Running',
        'ended' => 'Ended',
        'cancelled' => 'Cancelled',
    ];

    /** Planned or running: a company has at most one open pilot. */
    public const OPEN = ['planned', 'running'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date', 'targets' => 'array',
            'ended_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime'];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function family(): BelongsTo
    {
        return $this->belongsTo(CatalogFamily::class, 'catalog_family_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function people(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'pilot_people')->withPivot('tenant_id');
    }

    /** Today in the pilot's time zone. */
    public function today(?CarbonImmutable $now = null): CarbonImmutable
    {
        return ($now ?? CarbonImmutable::now())->setTimezone($this->timezone)->startOfDay();
    }

    public function state(?CarbonImmutable $now = null): string
    {
        $today = $this->today($now)->toDateString();

        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->ended_at !== null || $today > $this->ends_on->toDateString() => 'ended',
            $today >= $this->starts_on->toDateString() => 'running',
            default => 'planned',
        };
    }

    public function isOpen(?CarbonImmutable $now = null): bool
    {
        return in_array($this->state($now), self::OPEN, true);
    }

    /** Calendar days from the first to the last day. */
    public function days(): int
    {
        return (int) $this->starts_on->diffInDays($this->ends_on) + 1;
    }

    /**
     * The pilot's time as UTC moments: from the start of its first day to the
     * end of its last day, or to when it was ended early.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function window(): array
    {
        $from = CarbonImmutable::parse($this->starts_on->toDateString(), $this->timezone)->utc();
        $to = CarbonImmutable::parse($this->ends_on->toDateString(), $this->timezone)->addDay()->utc();
        if ($this->ended_at !== null && $this->ended_at->lt($to)) {
            $to = $this->ended_at->utc();
        }

        return [$from, $to];
    }

    /** The name the screens and the log use: "Pilot of Mount-On-Metal Tags, 17 Nov to 30 Nov 2026". */
    public function title(): string
    {
        $family = $this->family?->name ?? 'a family';
        $sameYear = $this->starts_on->year === $this->ends_on->year;

        return 'Pilot of '.$family.', '.$this->starts_on->format($sameYear ? 'j M' : 'j M Y').' to '.$this->ends_on->format('j M Y');
    }
}
