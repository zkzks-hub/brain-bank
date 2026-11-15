<?php

namespace App\Knowledge;

/**
 * A statement's value as the cross-check compares it (docs/KNOWLEDGE.md,
 * part 2), without AI. A value is read as one of:
 *
 * - number: its numbers in the base unit of one measure ("-40 to 185 °F" is
 *   [-40, 85] in °C; "1.5 in" is [38.1] in mm), sorted, so "50 x 20 mm" and
 *   "20 x 50 mm" are the same size;
 * - yes / no;
 * - words: the value's words, for chip names, materials, ratings.
 *
 * Two values are the same when their numbers are equal in the base unit:
 * exactly when both sources wrote the same system (metric, or imperial), and
 * within rounding (CONVERSION_TOLERANCE, or TEMPERATURE_TOLERANCE) when one
 * converted from the other. Words are the same when one value's words all
 * appear in the other's ("Monza R6" and "Impinj Monza R6"), unless only one of
 * them says "not". Anything else is a different value: two sources that say
 * different things are a conflict for a person to resolve, never averaged.
 */
final class Values
{
    /** Relative difference allowed between a metric value and an imperial one (rounded conversions). */
    public const CONVERSION_TOLERANCE = 0.02;

    /** Degrees Celsius allowed between a °C value and a converted °F one. */
    public const TEMPERATURE_TOLERANCE = 1.0;

    /** The unit each measure is compared in. */
    public const BASE = [
        'length' => 'mm', 'frequency' => 'MHz', 'mass' => 'g', 'temperature' => '°C', 'power' => 'mW', 'memory' => 'bit',
        'voltage' => 'V', 'current' => 'mA', 'time' => 'ms', 'percent' => '%', 'dbm' => 'dBm', 'dbi' => 'dBi', 'db' => 'dB',
    ];

    /**
     * Units as written (normalised: lower case, no spaces or dots) => [measure, factor to the base unit, system].
     * Fahrenheit is converted on its own (an offset, not a factor).
     */
    private const UNITS = [
        'mm' => ['length', 1, 'metric'], 'millimeter' => ['length', 1, 'metric'], 'millimeters' => ['length', 1, 'metric'],
        'millimetre' => ['length', 1, 'metric'], 'millimetres' => ['length', 1, 'metric'],
        'cm' => ['length', 10, 'metric'], 'centimeter' => ['length', 10, 'metric'], 'centimeters' => ['length', 10, 'metric'],
        'centimetre' => ['length', 10, 'metric'], 'centimetres' => ['length', 10, 'metric'],
        'm' => ['length', 1000, 'metric'], 'meter' => ['length', 1000, 'metric'], 'meters' => ['length', 1000, 'metric'],
        'metre' => ['length', 1000, 'metric'], 'metres' => ['length', 1000, 'metric'],
        'km' => ['length', 1000000, 'metric'],
        'in' => ['length', 25.4, 'imperial'], 'inch' => ['length', 25.4, 'imperial'], 'inches' => ['length', 25.4, 'imperial'],
        '"' => ['length', 25.4, 'imperial'], "''" => ['length', 25.4, 'imperial'],
        'ft' => ['length', 304.8, 'imperial'], 'foot' => ['length', 304.8, 'imperial'], 'feet' => ['length', 304.8, 'imperial'],
        "'" => ['length', 304.8, 'imperial'],
        'hz' => ['frequency', 0.000001, 'metric'], 'khz' => ['frequency', 0.001, 'metric'], 'mhz' => ['frequency', 1, 'metric'],
        'ghz' => ['frequency', 1000, 'metric'],
        'mg' => ['mass', 0.001, 'metric'], 'g' => ['mass', 1, 'metric'], 'gram' => ['mass', 1, 'metric'], 'grams' => ['mass', 1, 'metric'],
        'kg' => ['mass', 1000, 'metric'], 'kilogram' => ['mass', 1000, 'metric'], 'kilograms' => ['mass', 1000, 'metric'],
        'oz' => ['mass', 28.349523125, 'imperial'], 'ounce' => ['mass', 28.349523125, 'imperial'], 'ounces' => ['mass', 28.349523125, 'imperial'],
        'lb' => ['mass', 453.59237, 'imperial'], 'lbs' => ['mass', 453.59237, 'imperial'], 'pound' => ['mass', 453.59237, 'imperial'],
        'pounds' => ['mass', 453.59237, 'imperial'],
        '°c' => ['temperature', 1, 'metric'], 'c' => ['temperature', 1, 'metric'], 'degc' => ['temperature', 1, 'metric'],
        'degreec' => ['temperature', 1, 'metric'], 'degreesc' => ['temperature', 1, 'metric'], 'celsius' => ['temperature', 1, 'metric'],
        'degreescelsius' => ['temperature', 1, 'metric'], '°celsius' => ['temperature', 1, 'metric'],
        '°f' => ['temperature', 'f', 'imperial'], 'f' => ['temperature', 'f', 'imperial'], 'degf' => ['temperature', 'f', 'imperial'],
        'degreef' => ['temperature', 'f', 'imperial'], 'degreesf' => ['temperature', 'f', 'imperial'],
        'fahrenheit' => ['temperature', 'f', 'imperial'], 'degreesfahrenheit' => ['temperature', 'f', 'imperial'],
        'mw' => ['power', 1, 'metric'], 'w' => ['power', 1000, 'metric'], 'μw' => ['power', 0.001, 'metric'], 'uw' => ['power', 0.001, 'metric'],
        'dbm' => ['dbm', 1, 'metric'], 'dbi' => ['dbi', 1, 'metric'], 'db' => ['db', 1, 'metric'],
        'bit' => ['memory', 1, 'metric'], 'bits' => ['memory', 1, 'metric'], 'byte' => ['memory', 8, 'metric'], 'bytes' => ['memory', 8, 'metric'],
        'kbit' => ['memory', 1000, 'metric'], 'kbits' => ['memory', 1000, 'metric'],
        'v' => ['voltage', 1, 'metric'], 'vdc' => ['voltage', 1, 'metric'], 'mv' => ['voltage', 0.001, 'metric'], 'volt' => ['voltage', 1, 'metric'],
        'volts' => ['voltage', 1, 'metric'],
        'ma' => ['current', 1, 'metric'], 'a' => ['current', 1000, 'metric'], 'μa' => ['current', 0.001, 'metric'], 'ua' => ['current', 0.001, 'metric'],
        'ms' => ['time', 1, 'metric'], 's' => ['time', 1000, 'metric'], 'sec' => ['time', 1000, 'metric'], 'second' => ['time', 1000, 'metric'],
        'seconds' => ['time', 1000, 'metric'], 'μs' => ['time', 0.001, 'metric'], 'us' => ['time', 0.001, 'metric'],
        '%' => ['percent', 1, 'metric'], 'percent' => ['percent', 1, 'metric'],
    ];

    /** Words around numbers that do not change them ("up to 6 m", "-40 to 85"). */
    private const QUALIFIERS = [
        'to', 'up', 'upto', 'max', 'maximum', 'min', 'minimum', 'approx', 'approximately', 'about', 'around', 'typ', 'typical',
        'typically', 'nominal', 'from', 'between', 'and', 'x', 'by', 'range', 'of', 'ca', 'c.a', 'over', 'under', 'less', 'than',
        'at', 'least', 'most',
    ];

    /** Words never compared: they carry no meaning of their own in a value. */
    private const STOP = ['the', 'a', 'an', 'of', 'for', 'is', 'are', 'with', 'to', 'and', 'or'];

    private const NEGATION = ['no', 'not', 'non', 'none', 'without', 'never', 'cannot', 'unsuitable'];

    private const YES = ['yes', 'y', 'true', 'supported', 'included'];

    private const NO = ['no', 'n', 'false', 'none', 'not supported', 'not included'];

    /**
     * How the cross-check reads a value.
     *
     * @return array{type: string, measure: ?string, unit: ?string, system: ?string, numbers: list<float>, words: list<string>, flag: ?bool}
     */
    public static function read(string $value, ?string $unit = null): array
    {
        $text = self::prepare($value);
        $words = self::words($text.' '.($unit !== null ? self::prepare($unit) : ''));
        $read = ['type' => 'words', 'measure' => null, 'unit' => null, 'system' => null, 'numbers' => [], 'words' => $words, 'flag' => null];

        if ($unit === null || trim($unit) === '') {
            if (in_array($text, self::YES, true)) {
                return ['type' => 'flag', 'flag' => true] + $read;
            }
            if (in_array($text, self::NO, true)) {
                return ['type' => 'flag', 'flag' => false] + $read;
            }
        }

        $numbers = self::numbers($text, $unit);

        return $numbers === null ? $read : array_merge($read, $numbers, ['type' => 'number']);
    }

    /** Whether two values (from read()) say the same thing. */
    public static function same(array $a, array $b): bool
    {
        if ($a['type'] === 'flag' || $b['type'] === 'flag') {
            return $a['type'] === $b['type'] && $a['flag'] === $b['flag'];
        }
        if ($a['type'] === 'number' && $b['type'] === 'number') {
            return self::sameNumbers($a, $b);
        }

        return self::sameWords($a['words'], $b['words']);
    }

    /** The key two values share when they are the same words (used for applications, limits and the like). */
    public static function key(array $read): string
    {
        return match ($read['type']) {
            'flag' => $read['flag'] ? 'yes' : 'no',
            'number' => implode(' ', array_map([self::class, 'format'], $read['numbers'])).' '.($read['unit'] ?? ''),
            default => implode(' ', $read['words']),
        };
    }

    /** "-40, 85 °C": how the value was compared, for the screens. */
    public static function label(array $read): string
    {
        return match ($read['type']) {
            'flag' => $read['flag'] ? 'yes' : 'no',
            'number' => trim(implode(', ', array_map([self::class, 'format'], $read['numbers'])).' '.($read['unit'] ?? '')),
            default => implode(' ', $read['words']),
        };
    }

    /** Whether a text (as written in a unit field or after a number) is a unit this class knows. */
    public static function isUnit(string $text): bool
    {
        return isset(self::UNITS[self::unitKey($text)]);
    }

    private static function sameNumbers(array $a, array $b): bool
    {
        if ($a['measure'] !== null && $b['measure'] !== null && $a['measure'] !== $b['measure']) {
            return false; // a length is never a frequency
        }
        if (count($a['numbers']) !== count($b['numbers'])) {
            return false;
        }
        $converted = $a['system'] !== null && $b['system'] !== null && $a['system'] !== $b['system'];
        foreach ($a['numbers'] as $i => $x) {
            $y = $b['numbers'][$i];
            $allowed = match (true) {
                ! $converted => 1e-9 * max(1.0, abs($x), abs($y)),
                ($a['measure'] ?? $b['measure']) === 'temperature' => self::TEMPERATURE_TOLERANCE,
                default => self::CONVERSION_TOLERANCE * max(abs($x), abs($y)),
            };
            if (abs($x - $y) > $allowed) {
                return false;
            }
        }

        return true;
    }

    /** @param list<string> $a @param list<string> $b */
    private static function sameWords(array $a, array $b): bool
    {
        if ($a === [] || $b === []) {
            return false;
        }
        $negA = array_intersect($a, self::NEGATION) !== [];
        $negB = array_intersect($b, self::NEGATION) !== [];
        if ($negA !== $negB) {
            return false; // "suitable for metal" is not "not suitable for metal"
        }
        [$short, $long] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        return array_diff($short, $long) === [];
    }

    /**
     * The numbers of a value in its measure's base unit, or null when the value
     * is not a measure (words remain that are not units or qualifiers, such as
     * "Monza R6" or "6 m on metal", or numbers of two different measures).
     *
     * @return array{measure: ?string, unit: ?string, system: ?string, numbers: list<float>}|null
     */
    private static function numbers(string $text, ?string $unit): ?array
    {
        // Alternates in brackets ("6 m (20 ft)") or after a spaced slash ("85 °c / 185 °f"): the first form counts.
        $main = trim(preg_replace('/\([^()]*\)|\[[^\[\]]*\]/u', ' ', $text) ?? $text);
        if (str_contains($main, ' / ')) {
            $main = trim(explode(' / ', $main)[0]);
        }
        if ($main === '') {
            return null;
        }
        $main = preg_replace('/(?<=\d)\s*[x×*]\s*(?=[-+]?\d)/u', ' x ', $main) ?? $main;      // 50x20x3
        $main = preg_replace('/(?<=\d)\s*(?:-|~|…|\.\.\.?)\s*(?=[+]?\d)/u', ' to ', $main) ?? $main; // 860-960, -40~85 (a dash after a digit is a range, not a sign)
        $main = preg_replace('/(?<=\d)\s*(?:-|~)\s*(?=-\d)/u', ' to ', $main) ?? $main;           // -40 - -20
        $main = preg_replace('/±|\+\/-/u', ' ', $main) ?? $main;

        $pattern = '/(?<![\p{L}\d.,])([-+])?(\d{1,3}(?:,\d{3})+(?:\.\d+)?|\d+(?:[.,]\d+)?)(?![\d])(\s*)(°\s?[cf](?![\p{L}])|[\p{L}μµ%"\']+)?/u';
        if (! preg_match_all($pattern, $main, $found, PREG_SET_ORDER)) {
            return null;
        }

        $fieldUnit = $unit !== null && trim($unit) !== '' ? self::unitKey($unit) : null;
        $values = [];
        $rest = $main;
        foreach ($found as $match) {
            $number = self::number($match[2]);
            if ($number === null) {
                return null;
            }
            $number *= ($match[1] ?? '') === '-' ? -1 : 1;
            $after = isset($match[4]) ? self::unitKey($match[4]) : '';
            $own = $after !== '' && isset(self::UNITS[$after]) ? $after : null;
            if ($after !== '' && $own === null && ($match[3] ?? '') === '') {
                return null; // letters glued to the number that are no unit: a code such as "4QT"
            }
            $values[] = [$number, $own];
            $rest = self::without($rest, $match[0], $own !== null ? $match[0] : ($match[1] ?? '').$match[2]);
        }

        // Words left over must be qualifiers or the unit itself; anything else makes the value words.
        $left = array_filter(preg_split('/[^\p{L}μµ%"\']+/u', $rest, -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($w) => ! in_array($w, self::QUALIFIERS, true) && ! ($fieldUnit !== null && self::unitKey($w) === $fieldUnit) && ! isset(self::UNITS[self::unitKey($w)]));
        if ($left !== []) {
            return null;
        }

        $last = null;
        foreach (array_reverse($values) as [, $own]) {
            $last ??= $own;
        }
        $default = $fieldUnit !== null && $fieldUnit !== '' ? $fieldUnit : $last;
        $measure = null;
        $system = null;
        $out = [];
        foreach ($values as [$number, $own]) {
            $key = $own ?? $default;
            $known = $key !== null ? (self::UNITS[$key] ?? null) : null;
            if ($key !== null && $known === null) {
                $known = ['unit:'.$key, 1, null]; // a unit this class does not convert: compared as written
            }
            if ($known !== null) {
                if ($measure !== null && $measure !== $known[0]) {
                    return null; // two measures in one value
                }
                $measure = $known[0];
                $system ??= $known[2];
                $number = $known[1] === 'f' ? ($number - 32) * 5 / 9 : $number * $known[1];
            }
            $out[] = round($number, 9);
        }
        sort($out);

        return [
            'measure' => $measure,
            'unit' => $measure === null ? null : (self::BASE[$measure] ?? substr($measure, 5)),
            'system' => $system,
            'numbers' => $out,
        ];
    }

    /** The comparison form of a value: QuoteCheck's, with "IP 68" written "ip68". */
    private static function prepare(string $text): string
    {
        $text = QuoteCheck::normalize($text);

        return preg_replace('/\b(ip|nema)\s+(?=\d)/u', '$1', $text) ?? $text;
    }

    /** "2,500" is 2500, "2,5" is 2.5, "06" is 6. */
    private static function number(string $digits): ?float
    {
        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $digits)) {
            $digits = str_replace(',', '', $digits);
        }
        $digits = str_replace(',', '.', $digits);

        return is_numeric($digits) ? (float) $digits : null;
    }

    /** The text with the first occurrence of a matched number (and its unit) taken out. */
    private static function without(string $text, string $match, string $remove): string
    {
        $at = strpos($text, $match);
        if ($at === false) {
            return $text;
        }

        return substr($text, 0, $at).' '.substr($text, $at + strlen($remove));
    }

    /** "Deg. C" => "degc", "° F" => "°f", "µA" => "μa". */
    private static function unitKey(string $unit): string
    {
        $key = QuoteCheck::normalize($unit);
        $key = str_replace(['µ', ' ', '.'], ['μ', '', ''], $key);

        return $key === '°' ? '' : $key;
    }

    /**
     * The words of a value for comparing words: lower case, hyphens inside a
     * word dropped ("R6-P" is "r6p"), "6m" read as "6 m" when m is a unit,
     * numbers written plainly, and words that carry no meaning left out.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $text = preg_replace('/(?<=[\p{L}\d])-(?=[\p{L}\d])/u', '', $text) ?? $text;
        $text = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $text) ?? $text;
        $out = [];
        foreach (preg_split('/[^\p{L}\d.°%μ]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $word = trim($word, '.');
            if ($word === '' || in_array($word, self::STOP, true)) {
                continue;
            }
            if (preg_match('/^(\d+(?:\.\d+)?)([\p{L}°%μ]+)$/u', $word, $m) && isset(self::UNITS[self::unitKey($m[2])])) {
                $out[] = self::format((float) $m[1]);
                $out[] = $m[2];

                continue;
            }
            $out[] = is_numeric($word) ? self::format((float) $word) : $word;
        }

        return array_values(array_unique($out));
    }

    private static function format(float $number): string
    {
        $text = rtrim(rtrim(number_format($number, 6, '.', ''), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
