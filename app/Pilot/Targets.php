<?php

namespace App\Pilot;

/**
 * The targets a pilot is judged on (docs/PILOT.md "Targets"). Each one is a
 * number the CEO may change within its range when planning the pilot; the
 * values are saved with the pilot.
 *
 * Every target gets one verdict:
 * - met: the pilot reached it;
 * - missed: the pilot ended without reaching it, or (for a rate) it is out of
 *   reach with enough decisions counted;
 * - open: the pilot is still going and has not reached it yet;
 * - few: too few decisions to judge a rate yet (FEW_DECISIONS, FEW_RATED);
 * - waiting: judged only after the first full week.
 */
final class Targets
{
    /**
     * key => [default, min, max, label, unit, direction (at_least, at_most), hint].
     */
    public const DEFAULTS = [
        'minutes_week' => [10, 5, 120, 'Minutes each person gives a week', 'minutes', 'at_least',
            'The time the company asked of each person. Judged on every full week of the pilot.'],
        'seconds_card' => [60, 10, 600, 'Time on a card, the middle value', 'seconds', 'at_most',
            'Half of the cards take less than this. A family of 30 to 40 cards then fits in about three 10-minute sessions.'],
        'fast_share' => [10, 0, 50, 'Approvals in under 3 seconds', '%', 'at_most',
            'A card approved in under 3 seconds was most likely not read. A high share means the cards are approved without checking.'],
        'accuracy' => [80, 50, 100, 'Cards right as the pipeline gave them', '%', 'at_least',
            'Approved as shown, out of every card approved, corrected or marked not true. It tells whether the facts and drafts are worth a person\'s time.'],
        'coverage' => [80, 10, 100, 'Facts of the family checked', '%', 'at_least',
            'Approved or corrected, out of the family\'s facts that are not rejected.'],
        'conflicts' => [90, 10, 100, 'Conflicts settled', '%', 'at_least',
            'Facts where the sources disagree and a person decided which value is right.'],
        'test_right' => [80, 50, 100, 'Test answers rated right', '%', 'at_least',
            'Of the test questions the pilot\'s people asked about the family and rated, during the pilot.'],
    ];

    /** Fewest decisions before a rate of decisions is judged. */
    public const FEW_DECISIONS = 20;

    /** Fewest rated test answers before the test target is judged. */
    public const FEW_RATED = 5;

    public const VERDICTS = [
        'met' => 'Met',
        'missed' => 'Missed',
        'open' => 'Not reached yet',
        'few' => 'Too few to judge',
        'waiting' => 'After the first week',
    ];

    /** @return array<string, int> */
    public static function defaults(): array
    {
        return array_map(fn (array $target) => $target[0], self::DEFAULTS);
    }

    /**
     * Saved values, with the default for any missing or out-of-range one.
     *
     * @param  array<string, mixed>|null  $values
     * @return array<string, int>
     */
    public static function clean(?array $values): array
    {
        $clean = [];
        foreach (self::DEFAULTS as $key => [$default, $min, $max]) {
            $value = $values[$key] ?? null;
            $clean[$key] = is_numeric($value) && (int) $value >= $min && (int) $value <= $max ? (int) $value : $default;
        }

        return $clean;
    }

    /** "At least 10 minutes", "At most 60 seconds", "At least 80%". */
    public static function shown(string $key, int $value): string
    {
        [, , , , $unit, $direction] = self::DEFAULTS[$key];

        return ($direction === 'at_least' ? 'At least ' : 'At most ').$value.($unit === '%' ? '%' : ' '.$unit);
    }

    /** Is $measured on the right side of $target? */
    public static function reached(string $key, float $measured, int $target): bool
    {
        return self::DEFAULTS[$key][5] === 'at_least' ? $measured >= $target : $measured <= $target;
    }

    /** What was measured, as the pilot page and the report show it: "12 min", "48 s", "7.5%", or a dash. */
    public static function measuredText(string $key, ?float $value): string
    {
        if ($value === null) {
            return '–';
        }

        return match ($key) {
            'minutes_week' => number_format($value).' min',
            'seconds_card' => number_format($value).' s',
            default => rtrim(rtrim(number_format($value, 1), '0'), '.').'%',
        };
    }

    /** What a measure was counted from: "Over 42 decisions". */
    public static function sampleText(string $key, int $n): string
    {
        $plural = fn (string $one, string $many) => number_format($n).' '.($n === 1 ? $one : $many);

        return match ($key) {
            'minutes_week' => $n === 0 ? 'No full week yet' : 'Lowest of any person in '.$plural('full week', 'full weeks'),
            'seconds_card' => 'Over '.$plural('decision', 'decisions'),
            'fast_share' => 'Of '.$plural('approval', 'approvals'),
            'accuracy' => 'Of '.$plural('card', 'cards').' approved, corrected or marked not true',
            'coverage' => 'Of '.$plural('fact', 'facts'),
            'conflicts' => $n === 0 ? 'No conflict in this family' : 'Of '.$plural('conflict', 'conflicts'),
            'test_right' => 'Of '.$plural('rated answer', 'rated answers'),
            default => '',
        };
    }
}
