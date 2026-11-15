<?php

namespace App\Knowledge;

/**
 * Attribute names as the cross-check groups them (docs/KNOWLEDGE.md, part 2).
 * Sources name the same thing differently ("Operating temp.", "Operating
 * temperature range (°C)"); the key is the name in a plain form, then mapped
 * by the company's own list of names (Super Admin, facts page), then by the
 * short built-in list below. A name both lists miss stays its own attribute:
 * it is shown as a single-source fact, never merged by guessing.
 */
final class Attributes
{
    /** Longest key kept (the column is 120 characters). */
    public const MAX = 120;

    /** canonical name => names that mean the same in RFID product data. Kept short and unambiguous on purpose. */
    private const SAME = [
        'operating temperature' => ['operating temp', 'operating temperature range', 'operation temperature', 'working temperature',
            'working temperature range', 'temperature operating', 'operating temp range', 'ambient operating temperature'],
        'storage temperature' => ['storage temp', 'storage temperature range', 'temperature storage'],
        'read range' => ['read distance', 'reading distance', 'reading range', 'read range max', 'max read range', 'maximum read range',
            'maximum reading distance', 'max reading distance', 'max read distance', 'maximum read distance'],
        'frequency' => ['operating frequency', 'frequency range', 'frequency band', 'rf frequency', 'operational frequency', 'working frequency'],
        'ip rating' => ['ingress protection', 'ip', 'ip class', 'ip code', 'ingress protection rating', 'ip protection', 'protection rating'],
        'dimensions' => ['dimension', 'size', 'tag size', 'tag dimension', 'outer dimension', 'overall dimension', 'product dimension'],
        'weight' => ['mass', 'tag weight', 'net weight', 'product weight'],
        'chip' => ['ic', 'chip type', 'ic type', 'integrated circuit', 'chipset', 'chip model', 'rfid chip'],
        'epc memory' => ['epc', 'epc size', 'epc memory size', 'memory epc', 'epc bit'],
        'user memory' => ['user memory size', 'memory user', 'user bit'],
        'tid memory' => ['tid', 'tid size', 'memory tid'],
        'protocol' => ['air interface protocol', 'air interface', 'rfid protocol', 'air protocol', 'protocol standard'],
        'housing material' => ['casing material', 'case material', 'enclosure material', 'encasement material', 'housing'],
        'mounting' => ['mounting method', 'attachment', 'attachment method', 'mounting type', 'mount type', 'mounting option'],
        'polarization' => ['polarisation'],
        'color' => ['colour'],
    ];

    /** @var array<string, string>|null alias key => canonical key, built from SAME */
    private static ?array $builtIn = null;

    /**
     * The group key of an attribute name.
     *
     * @param  array<string, string>  $company  the company's names: alias key => key (AttributeSynonym::map())
     */
    public static function key(string $name, array $company = []): string
    {
        $base = self::base($name);
        $mapped = $company[$base] ?? $base;

        return self::builtIn()[$mapped] ?? $mapped;
    }

    /**
     * A name in plain form: lower case, a unit in brackets or after the last
     * comma left out ("Weight (g)", "Frequency, MHz"), "&" read as "and",
     * punctuation as spaces, a final "s" of longer words left out ("dimensions"),
     * "the" at the start left out.
     */
    public static function base(string $name): string
    {
        $text = QuoteCheck::normalize($name);
        $text = preg_replace_callback('/\(([^()]*)\)|\[([^\[\]]*)\]/u',
            fn ($m) => Values::isUnit(trim($m[1] !== '' ? $m[1] : ($m[2] ?? ''))) ? ' ' : ' '.($m[1] !== '' ? $m[1] : ($m[2] ?? '')).' ', $text) ?? $text;
        if (preg_match('/^(.*\S)\s*,\s*([^,]+)$/u', $text, $m) && Values::isUnit(trim($m[2]))) {
            $text = $m[1];
        }
        $text = preg_replace('/\s*(°\s?[cf]|%)\s*$/u', '', $text) ?? $text;
        $text = str_replace('&', ' and ', $text);
        $text = preg_replace('/(?<=[\p{L}\d])-(?=[\p{L}\d])/u', ' ', $text) ?? $text;
        $words = preg_split('/[^\p{L}\d]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (($words[0] ?? null) === 'the') {
            array_shift($words);
        }
        $words = array_map(fn ($w) => mb_strlen($w) > 3 && preg_match('/[^su]s$/u', $w) ? mb_substr($w, 0, -1) : $w, $words);

        return mb_substr(implode(' ', $words), 0, self::MAX);
    }

    /** @return array<string, string> */
    private static function builtIn(): array
    {
        if (self::$builtIn === null) {
            self::$builtIn = [];
            foreach (self::SAME as $canonical => $aliases) {
                $key = self::base($canonical);
                foreach ($aliases as $alias) {
                    self::$builtIn[self::base($alias)] = $key;
                }
            }
        }

        return self::$builtIn;
    }
}
