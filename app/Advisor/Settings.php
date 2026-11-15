<?php

namespace App\Advisor;

use App\Models\ActivityEntry;
use App\Models\Tenant;
use App\Models\User;
use App\Publishing\PublicCopy;

/**
 * A company's advisor settings (docs/ADVISOR.md), in the public database:
 * whether the advisor answers on the company's site, and its limits. Off
 * until the company's CEO or the Super Admin switches it on.
 */
final class Settings
{
    /** field => [default, min, max, label]; the limits a CEO may set. */
    public const LIMITS = [
        'conversation_turns' => [12, 3, 30, 'Questions in one conversation'],
        'daily_turns' => [300, 10, 5000, 'Questions a day, for the whole site'],
        'daily_spend' => [5.0, 0.5, 500.0, 'Spend a day, in US dollars'],
        'retention_days' => [90, 7, 365, 'Days a conversation is kept when it did not become an enquiry'],
    ];

    /**
     * The company's settings, with the defaults when none are saved.
     *
     * @return array{enabled: bool, conversation_turns: int, daily_turns: int, daily_spend: float, retention_days: int, updated_by: ?int, updated_at: ?string}
     */
    public static function for(int $tenant): array
    {
        $row = PublicCopy::db()->table('advisor_settings')->where('tenant_id', $tenant)->first();

        return [
            'enabled' => (bool) ($row->enabled ?? false),
            'conversation_turns' => (int) ($row->conversation_turns ?? self::LIMITS['conversation_turns'][0]),
            'daily_turns' => (int) ($row->daily_turns ?? self::LIMITS['daily_turns'][0]),
            'daily_spend' => (float) ($row->daily_spend ?? self::LIMITS['daily_spend'][0]),
            'retention_days' => (int) ($row->retention_days ?? self::LIMITS['retention_days'][0]),
            'updated_by' => isset($row->updated_by) ? (int) $row->updated_by : null,
            'updated_at' => $row->updated_at ?? null,
        ];
    }

    /** CEOs of the company and the Super Admin decide whether the advisor answers, and its limits. */
    public static function canChange(User $user, ?Tenant $company): bool
    {
        return $company !== null && $user->managesPeopleIn($company);
    }

    /**
     * Save the settings; logs what changed. Returns false when nothing changed.
     *
     * @param  array{enabled: bool, conversation_turns: int, daily_turns: int, daily_spend: float, retention_days: int}  $new
     * @param  array<string, string>  $note  added to the log entry (the test runs, or the Super Admin's override)
     */
    public static function save(Tenant $company, User $user, array $new, array $note = []): bool
    {
        $old = self::for($company->id);
        $values = ['enabled' => (bool) $new['enabled']];
        foreach (self::LIMITS as $field => [$default, $min, $max]) {
            $value = $new[$field] ?? $old[$field];
            $values[$field] = is_float($default) ? round(min(max((float) $value, $min), $max), 2) : (int) min(max((int) $value, $min), $max);
        }

        $before = [];
        $after = [];
        foreach ($values as $field => $value) {
            if ($old[$field] != $value) {
                $before[$field] = self::shown($field, $old[$field]);
                $after[$field] = self::shown($field, $value);
            }
        }
        if ($after === []) {
            return false;
        }

        $now = now();
        PublicCopy::db()->table('advisor_settings')->upsert(
            [['tenant_id' => $company->id] + $values + ['updated_by' => $user->id, 'created_at' => $now, 'updated_at' => $now]],
            ['tenant_id'], array_merge(array_keys($values), ['updated_by', 'updated_at']));
        ActivityEntry::record('advisor.settings_changed', $company, $company, before: $before, after: $after + $note, actor: $user);

        return true;
    }

    /** A value as the log and the screen show it. */
    public static function shown(string $field, mixed $value): string
    {
        return match ($field) {
            'enabled' => $value ? 'On' : 'Off',
            'daily_spend' => '$'.number_format((float) $value, 2),
            default => number_format((int) $value),
        };
    }
}
