<?php

namespace App\Knowledge;

/**
 * The family questions of tier B (architecture doc section 5, "Three tiers of
 * knowledge"): what only the company knows about choosing and selling a
 * product family. Each question is drafted by AI from the family's facts
 * (Drafter) and reviewed as cards by the people who hold its topic
 * (system plan 5.3). Keys are stored on cards: never rename one.
 */
final class Questions
{
    /** key => [topic, question, what a good answer holds] */
    public const ALL = [
        'applications' => ['T2', 'Which applications does this family really serve?',
            'Uses the facts support, such as the surfaces, places or processes the products are made for.'],
        'not_for' => ['T2', 'Where should this family not be offered?',
            'Uses the facts rule out, for example because of a limit, a range or a material.'],
        'field_limits' => ['T3', 'What limits show up in the field?',
            'Mounting, metal and liquids, temperature, distance or other conditions that change how the products perform.'],
        'buyers' => ['T4', 'Who typically buys this family, and in which industries?',
            'Kinds of buyer and industries that the uses and specifications point to.'],
        'customer_questions' => ['T5', 'What do customers ask before they buy this family?',
            'The questions a buyer needs answered to choose between the products, with the facts that answer them.'],
        'misunderstandings' => ['T5', 'What do customers misunderstand about this family?',
            'Figures that are easy to misread, such as a range measured in one condition and used in another.'],
        'competitors' => ['T6', 'How does this family compare with what competitors claim?',
            'Only what the facts allow to compare: what the products do, under which conditions. No competitor names or figures that are not in the facts.'],
        'compatibility' => ['T7', 'What works with this family?',
            'Readers, printers, software, standards or accessories the products work with, and what to check before ordering.'],
    ];

    public static function exists(string $key): bool
    {
        return isset(self::ALL[$key]);
    }

    public static function topic(string $key): string
    {
        return self::ALL[$key][0] ?? 'T5';
    }

    public static function text(string $key): string
    {
        return self::ALL[$key][1] ?? $key;
    }

    public static function hint(string $key): string
    {
        return self::ALL[$key][2] ?? '';
    }

    /** @return list<string> the question keys, in drafting order */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }
}
