<?php

namespace App\Access;

/**
 * The fixed list of permission switches (system plan 5.4) and the department
 * defaults (5.5). Not a free-form permission builder: a person holds a set of
 * these keys per company, stored on the membership.
 *
 * Department defaults are copied to a person when they join a department;
 * changing a department's defaults later does not change the people already in it.
 */
final class Permissions
{
    /** Group => [label, hint, switches key => label], in screen order. */
    public const GROUPS = [
        'review' => ['Review', null, [
            'R1' => 'Review cards in my topics (approve, correct, skip)',
            'R2' => 'Add statements',
            'R3' => 'Test the advisor',
        ]],
        'topics' => ['Card topics', 'Which review cards reach this person.', [
            'T1' => 'Spec conflicts and specs that must be true',
            'T2' => 'Applications the product family really serves',
            'T3' => 'Limits and field notes',
            'T4' => 'Typical buyer and industries that buy',
            'T5' => 'Questions customers ask and what they misunderstand',
            'T6' => 'Competitor claims',
            'T7' => 'FAQ and compatibility',
        ]],
        'knowledge' => ['Knowledge desk', null, [
            'K1' => 'Edit facts and sources',
            'K2' => 'Bulk-approve manufacturer specs',
            'K3' => 'Make a fact public, inside the signed policy',
            'K4' => 'Prepare publish batches',
            'K5' => 'Sign publish batches',
        ]],
        'website' => ['Website', null, [
            'W1' => 'Prepare change batches',
            'W2' => 'Apply and undo change batches on the site',
            'W3' => 'Work on content drafts',
        ]],
        'monitoring' => ['Monitoring', null, [
            'M1' => "See my department's activity",
            'M2' => 'See all activity',
            'M3' => 'See advisor conversations and leads',
            'M4' => 'Export data',
        ]],
        'collaboration' => ['Collaboration', null, [
            'C1' => 'Use the AI chat',
            'C2' => 'Public room',
            'C3' => 'Private messages',
            'C4' => 'Assign tasks to other people',
        ]],
    ];

    /** A CEO's switches. Managing people comes with the level, not a switch. */
    public const CEO = ['R3', 'K5', 'M2', 'M3', 'M4', 'C1', 'C4'];

    /**
     * Departments every new company starts with. The platform team is the
     * product operator's own people working inside the company: they need
     * two-step verification, and only the Super Admin edits them or places
     * people in it (the CEO sees them and their activity).
     */
    public const DEFAULT_DEPARTMENTS = [
        ['name' => 'Sales', 'permissions' => ['R1', 'R2', 'R3', 'T4', 'T5', 'T6', 'M3', 'C1'], 'platform_team' => false],
        ['name' => 'Site Engineer', 'permissions' => ['R1', 'R2', 'R3', 'T1', 'T2', 'T3', 'C1'], 'platform_team' => false],
        ['name' => 'Tech Support', 'permissions' => ['R1', 'R2', 'R3', 'T3', 'T5', 'T7', 'C1'], 'platform_team' => false],
        ['name' => 'Website Admin', 'permissions' => ['W2', 'W3'], 'platform_team' => false],
        ['name' => 'Platform team', 'permissions' => ['K1', 'K2', 'K3', 'K4', 'W1', 'M3', 'C1', 'C4'], 'platform_team' => true],
    ];

    /** @return array<string, string> every switch key => label */
    public static function all(): array
    {
        return array_merge(...array_map(fn (array $group) => $group[2], array_values(self::GROUPS)));
    }

    /** Valid keys only, without repeats, in catalog order. */
    public static function clean(mixed $keys): array
    {
        $keys = is_array($keys) ? array_map('strval', $keys) : [];

        return array_values(array_intersect(array_keys(self::all()), $keys));
    }

    public static function label(string $key): string
    {
        return self::all()[$key] ?? $key;
    }
}
