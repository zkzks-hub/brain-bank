<?php

namespace App\Prototype;

/**
 * Sample content for the S1 prototype screens (dashboard and review session),
 * shown to the Super Admin for approval of the look before S2.
 * Nothing here is real data and nothing is stored. Product names are made up.
 * Delete this class when the real screens read the knowledge tables (S3 to S5).
 */
final class SampleData
{
    public const WORKSPACE = 'RFID Canada';

    public static function dashboard(): array
    {
        return [
            'period' => 'Week of 9 to 15 Nov 2026',
            'stats' => [
                'waiting' => 46,
                'conflicts' => 7,
                'sessions' => 12,
                'sessions_change' => '+4 on last week',
                'people' => 5,
                'failed_jobs' => 1,
                'spend' => 18.40,
                'budget' => 60,
            ],
            'families' => [
                ['name' => 'Mount-On-Metal Tags', 'pilot' => true, 'approved' => 142, 'review' => 38, 'gaps' => 27],
                ['name' => 'Hard Tags', 'pilot' => false, 'approved' => 0, 'review' => 18, 'gaps' => 41],
                ['name' => 'UHF Inlays and Labels', 'pilot' => false, 'approved' => 0, 'review' => 0, 'gaps' => 0],
                ['name' => 'Handheld Readers', 'pilot' => false, 'approved' => 0, 'review' => 0, 'gaps' => 0],
                ['name' => 'Fixed Readers and Antennas', 'pilot' => false, 'approved' => 0, 'review' => 0, 'gaps' => 0],
            ],
            'topics' => [
                ['name' => 'Spec conflicts', 'department' => 'Site Engineer', 'count' => 7],
                ['name' => 'Applications', 'department' => 'Site Engineer', 'count' => 9],
                ['name' => 'Limits and field notes', 'department' => 'Site Engineer, Tech Support', 'count' => 6],
                ['name' => 'Buyers and industries', 'department' => 'Sales', 'count' => 8],
                ['name' => 'Customer questions', 'department' => 'Sales, Tech Support', 'count' => 11],
                ['name' => 'Competitor claims', 'department' => 'Sales', 'count' => 2],
                ['name' => 'FAQ and compatibility', 'department' => 'Tech Support', 'count' => 3],
            ],
            'conflicts' => [
                ['what' => 'MT-110 read range on steel', 'a' => '6 m', 'a_source' => 'Datasheet', 'b' => '8 m', 'b_source' => 'Product page'],
                ['what' => 'MT-200 lowest working temperature', 'a' => '−40 °C', 'a_source' => 'Datasheet', 'b' => '−25 °C', 'b_source' => 'Distributor sheet'],
                ['what' => 'MT-300 ingress rating', 'a' => 'IP68', 'a_source' => 'Datasheet', 'b' => 'IP67', 'b_source' => 'Product page'],
            ],
            'activity' => [
                ['who' => 'Nadia R.', 'initials' => 'NR', 'what' => 'approved 6 cards in Mount-On-Metal Tags', 'where' => 'Site Engineer', 'when' => '12 min ago'],
                ['who' => 'Omar K.', 'initials' => 'OK', 'what' => 'corrected a statement on buyer industries', 'where' => 'Sales', 'when' => '40 min ago', 'chip' => ['info', 'info', 'Waiting for a check']],
                ['who' => 'Lina S.', 'initials' => 'LS', 'what' => 'forwarded a customer question to Site Engineer', 'where' => 'Tech Support', 'when' => '1 h ago'],
                ['who' => 'System', 'icon' => 'draft', 'what' => 'read 24 product pages into Hard Tags', 'where' => 'Import', 'when' => '2 h ago'],
                ['who' => 'System', 'icon' => 'alert-triangle', 'what' => 'could not re-fetch the MT-300 datasheet', 'where' => 'Import', 'when' => '3 h ago', 'chip' => ['danger', 'alert-circle', 'Failed']],
                ['who' => 'Nadia R.', 'initials' => 'NR', 'what' => 'earned the badge First session', 'where' => 'Site Engineer', 'when' => 'Yesterday', 'chip' => ['brass', 'award', 'Badge']],
            ],
        ];
    }

    /** Five cards from the pilot family, one of each kind the review app shows. */
    public static function cards(): array
    {
        return [
            1 => [
                'topic' => 'Spec conflict',
                'product' => 'MT-110',
                'statement' => 'The MT-110 reads up to 6 m when mounted on steel.',
                'ask' => 'Two sources disagree. Which value holds in the field?',
                'sources' => [
                    ['quote' => 'Read range on metal: up to 6.0 m (fixed reader, 4 W EIRP).', 'where' => 'MT-110 datasheet, rev C, page 2', 'fetched' => '12 Nov 2026'],
                    ['quote' => 'Reads up to 8 m, even on metal surfaces.', 'where' => 'MT-110 product page', 'fetched' => '12 Nov 2026', 'disagrees' => true],
                ],
                'routed' => 'Site Engineer',
            ],
            2 => [
                'topic' => 'Applications',
                'product' => 'MT-110',
                'statement' => 'The MT-110 suits returnable steel containers and tool tracking in workshops.',
                'ask' => 'Is this a use you have seen customers buy it for?',
                'sources' => [
                    ['quote' => 'Designed for returnable transport items, steel cages and tools.', 'where' => 'MT-110 product page', 'fetched' => '12 Nov 2026'],
                ],
                'routed' => 'Site Engineer',
            ],
            3 => [
                'topic' => 'Limits and field notes',
                'product' => 'MT-200',
                'statement' => 'Read range drops when the MT-200 sits closer than 5 mm to a metal edge.',
                'ask' => 'Does this match what installers report?',
                'sources' => [
                    ['quote' => 'Keep at least 5 mm from edges of the metal surface for best performance.', 'where' => 'Mounting guide, page 4', 'fetched' => '11 Nov 2026'],
                ],
                'routed' => 'Site Engineer',
            ],
            4 => [
                'topic' => 'FAQ and compatibility',
                'product' => 'MT-200',
                'statement' => 'The MT-200 works with any fixed or handheld reader that supports EPC Gen2 (ISO/IEC 18000-63).',
                'ask' => 'Is there a reader family customers had trouble with?',
                'sources' => [
                    ['quote' => 'Air interface: EPC Gen2 v2, ISO/IEC 18000-63.', 'where' => 'MT-200 datasheet, page 1', 'fetched' => '11 Nov 2026'],
                ],
                'routed' => 'Tech Support',
            ],
            5 => [
                'topic' => 'Customer questions',
                'product' => 'MT-300',
                'statement' => 'Customers often ask whether the MT-300 survives an industrial washer. It is rated IP68.',
                'ask' => 'Is the answer complete enough to give a customer?',
                'sources' => [
                    ['quote' => 'Ingress protection: IP68. Withstands high-pressure wash-down.', 'where' => 'MT-300 datasheet, page 2', 'fetched' => '10 Nov 2026'],
                ],
                'routed' => 'Sales',
            ],
        ];
    }

    /** Who a card can be forwarded to. */
    public static function forwardTargets(): array
    {
        return [
            'site-engineer' => 'Site Engineer team',
            'tech-support' => 'Tech Support team',
            'sales' => 'Sales team',
            'nadia' => 'Nadia R. (Site Engineer)',
            'board' => 'Open board: anyone with this topic',
        ];
    }

    /** Why a statement stays internal. */
    public static function internalReasons(): array
    {
        return [
            'commercial' => 'Pricing or commercial terms',
            'customer' => 'Names a customer or a project',
            'unconfirmed' => 'Not confirmed yet',
            'other' => 'Another reason',
        ];
    }
}
