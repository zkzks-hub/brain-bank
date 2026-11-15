<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * One line of the activity log: who did what to which object, when, from where.
 * Append only. record() is the only way in; updates and deletes are refused.
 * One exception: App\Support\Retention blanks ip_address and device after
 * Retention::MONTHS (privacy), through the query builder.
 */
class ActivityEntry extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'activity_log';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('The activity log is append only.'));
        static::deleting(fn () => throw new LogicException('The activity log is append only.'));
        // Notifications are written from the same entries (docs/WORK.md "Part 2"), so the two never disagree.
        static::created(function (self $entry) {
            \App\Work\Notices::fromEntry($entry);
            // Points are written from the same entries too (docs/REWARDS.md): each one tied to the logged result.
            \App\Rewards\Points::fromEntry($entry);
            // Badges after the points, since three of them count the points lines this entry wrote.
            \App\Rewards\Badges::fromEntry($entry);
        });
    }

    /**
     * Write an entry for the signed-in person (or $actor) on the current request.
     *
     * @param  array<string, mixed>  $before  the changed fields as they were
     * @param  array<string, mixed>  $after  the same fields as they are now
     * @param  ?string  $kind  who acted when it is not the actor: "guest" for someone not signed in, "connector" for the client site
     */
    public static function record(string $action, ?Tenant $tenant = null, ?Model $subject = null,
        array $before = [], array $after = [], ?User $actor = null, ?string $kind = null): self
    {
        $request = request();
        $actor ??= in_array($kind, ['system', 'connector'], true) ? null : $request->user(); // the system and the site connector act for nobody
        $session = $request->hasSession() ? $request->session()->getId() : null;

        return static::create([
            'tenant_id' => $tenant?->id,
            'user_id' => $actor?->id,
            'actor' => $kind ?? ($actor ? 'person' : 'system'),
            'action' => $action,
            'subject_type' => $subject ? self::subjectType($subject) : null,
            'subject_id' => $subject?->getKey(),
            'before' => $before ?: null,
            'after' => $after ?: null,
            'ip_address' => $request->ip(),
            'device' => mb_substr((string) $request->userAgent(), 0, 255) ?: null,
            'session' => $session ? substr(hash('sha256', $session), 0, 16) : null,
        ]);
    }

    /**
     * The changed fields of a model that is about to be saved, as [before, after].
     * Fields in $redact are logged as changed without their text (free notes).
     */
    public static function changes(Model $model, array $redact = []): array
    {
        $after = [];
        $before = [];
        foreach (array_keys($model->getDirty()) as $field) {
            if (in_array($field, ['created_at', 'updated_at'], true)) {
                continue;
            }
            $redacted = in_array($field, $redact, true);
            $dateOnly = in_array($model->getCasts()[$field] ?? null, ['date', 'immutable_date'], true);
            $before[$field] = $redacted ? '…' : self::plain($model->getOriginal($field), $dateOnly);
            $after[$field] = $redacted ? '(changed)' : self::plain($model->getAttribute($field), $dateOnly);
        }

        return [$before, $after];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    private static function subjectType(Model $subject): string
    {
        return match (true) {
            $subject instanceof Tenant => 'company',
            $subject instanceof Subscription => 'contract',
            $subject instanceof User => 'account',
            $subject instanceof Invitation => 'invitation',
            $subject instanceof Membership => 'membership',
            $subject instanceof Department => 'department',
            $subject instanceof AiProvider => 'ai_provider',
            $subject instanceof AiModel => 'ai_model',
            $subject instanceof AiRoute => 'ai_route',
            $subject instanceof AiBoost => 'ai_boost',
            $subject instanceof SiteConnector => 'site_connector',
            $subject instanceof SiteBatch => 'site_batch',
            $subject instanceof CatalogExport => 'catalog_export',
            $subject instanceof ReviewSession => 'review_session',
            $subject instanceof PublishBatch => 'publish_batch',
            $subject instanceof PublishPolicy => 'publish_policy',
            default => strtolower(class_basename($subject)),
        };
    }

    /** Dates as Y-m-d, date-times with their time (UTC, as everywhere in the app; quality review L12). */
    private static function plain(mixed $value, bool $dateOnly = false): mixed
    {
        return $value instanceof \DateTimeInterface ? $value->format($dateOnly ? 'Y-m-d' : 'Y-m-d H:i') : $value;
    }
}
