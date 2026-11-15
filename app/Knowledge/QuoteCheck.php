<?php

namespace App\Knowledge;

use Normalizer;

/**
 * The quote check (architecture doc section 6, step 4; docs/KNOWLEDGE.md
 * "Quote check"). No AI: a statement is kept only when its quote is in the
 * source text and the quote holds its value. Everything else is dropped with
 * the reason, so an invented statement never moves on.
 *
 * Both sides are compared after the same normalisation: Unicode compatibility
 * forms (ligatures, full-width signs), dash and quotation mark styles, soft
 * hyphens and words split over a line end, upper and lower case, and runs of
 * white space. When that still differs, a second comparison also ignores
 * spaces and the marks a PDF or a table often moves (: | ; quotes, brackets,
 * bullets); it keeps every letter, digit, sign, decimal point and unit mark in
 * order, so "6.5 m" never matches "65 m". Such a match is marked "spacing".
 */
final class QuoteCheck
{
    /** A quote shorter than this (after normalising, without spaces) cannot be checked. */
    public const MIN_QUOTE = 4;

    /** Share of a word value's words that must be in the quote. */
    public const WORD_SHARE = 0.5;

    private const LOOSE_DROP = '/[\s:|;"\'`*•·()\[\]{}_<>«»]+/u';

    /**
     * The text ready for many checks: normalised per page, pages joined by a
     * space, with where each page starts.
     *
     * @return array{exact: string, loose: string, starts: list<int>, looseStarts: list<int>}
     */
    public static function prepare(string $text): array
    {
        $exact = '';
        $loose = '';
        $starts = [];
        $looseStarts = [];
        foreach (explode("\f", $text) as $i => $page) {
            $page = self::normalize($page);
            $exact .= ($i > 0 ? ' ' : '');
            $starts[] = strlen($exact);
            $exact .= $page;
            $looseStarts[] = strlen($loose);
            $loose .= self::loosen($page);
        }

        return ['exact' => $exact, 'loose' => $loose, 'starts' => $starts, 'looseStarts' => $looseStarts];
    }

    /**
     * @param  array  $prepared  from prepare()
     * @return array{result: string, reason: ?string, match: ?string, offset: ?int, page: ?int}
     */
    public static function check(array $prepared, string $quote, string $value, ?string $unit, string $attribute = ''): array
    {
        $exactQuote = self::normalize($quote);
        $looseQuote = self::loosen($exactQuote);
        $dropped = fn (string $reason) => ['result' => 'dropped', 'reason' => $reason, 'match' => null, 'offset' => null, 'page' => null];

        if (mb_strlen($looseQuote) < self::MIN_QUOTE || ! preg_match('/[\p{L}\p{N}]/u', $looseQuote)) {
            return $dropped('quote_short');
        }

        $offset = strpos($prepared['exact'], $exactQuote);
        $match = 'exact';
        $page = null;
        if ($offset !== false) {
            $page = self::page($prepared['starts'], $offset);
        } else {
            $at = strpos($prepared['loose'], $looseQuote);
            if ($at === false) {
                return $dropped('quote_missing');
            }
            $match = 'spacing';
            $page = self::page($prepared['looseStarts'], $at);
            $offset = null;
        }

        if (! self::holdsValue($exactQuote, $value, $attribute)) {
            return $dropped('value_missing');
        }
        if (! self::holdsUnit($looseQuote, $unit)) {
            return $dropped('unit_missing');
        }

        return ['result' => 'verified', 'reason' => null, 'match' => $match, 'offset' => $offset,
            'page' => count($prepared['starts']) > 1 ? $page : null];
    }

    /**
     * Whether a quote is in the prepared text, with the same normalising as
     * check(), without a value to look for (added text, docs/KNOWLEDGE.md
     * "Review app, part 2"). Null when found, else quote_short or quote_missing.
     */
    public static function find(array $prepared, string $quote): ?string
    {
        $exactQuote = self::normalize($quote);
        $looseQuote = self::loosen($exactQuote);
        if (mb_strlen($looseQuote) < self::MIN_QUOTE || ! preg_match('/[\p{L}\p{N}]/u', $looseQuote)) {
            return 'quote_short';
        }

        return str_contains($prepared['exact'], $exactQuote) || str_contains($prepared['loose'], $looseQuote) ? null : 'quote_missing';
    }

    /** The comparison form of a text (see the class note). */
    public static function normalize(string $text): string
    {
        $text = strtr($text, [
            "\u{00BA}" => '°', "\u{02DA}" => '°',                       // ordinal and ring signs typed for degrees
            "\u{00AD}" => '', "\u{200B}" => '', "\u{200C}" => '', "\u{200D}" => '', "\u{2060}" => '', "\u{FEFF}" => '',
            "\u{2010}" => '-', "\u{2011}" => '-', "\u{2012}" => '-', "\u{2013}" => '-', "\u{2014}" => '-', "\u{2015}" => '-', "\u{2212}" => '-',
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201A}" => "'", "\u{201B}" => "'", "\u{2032}" => "'",
            "\u{201C}" => '"', "\u{201D}" => '"', "\u{201E}" => '"', "\u{201F}" => '"', "\u{2033}" => '"',
        ]);
        if (class_exists(Normalizer::class)) {
            $text = Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text;
        }
        $text = preg_replace('/(\p{L})-[^\S\n]*\n\s*(\p{Ll})/u', '$1$2', $text) ?? $text;   // "tempera-\nture"

        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($text, 'UTF-8')) ?? $text);
    }

    private static function loosen(string $normalized): string
    {
        return preg_replace(self::LOOSE_DROP, '', $normalized) ?? $normalized;
    }

    /** The page (from 1) an offset falls on. */
    private static function page(array $starts, int $offset): int
    {
        $page = 1;
        foreach ($starts as $i => $start) {
            if ($offset >= $start) {
                $page = $i + 1;
            }
        }

        return $page;
    }

    /**
     * Every number of the value is in the quote; a value of words has at least
     * WORD_SHARE of its words there. "Yes" needs the attribute's words in the
     * quote, "No" also a word of negation.
     */
    public static function holdsValue(string $quote, string $value, string $attribute = ''): bool
    {
        $value = self::normalize($value);
        $numbers = self::numbers($value);
        $have = self::numbers($quote);
        foreach ($numbers as $number) {
            if (! in_array($number, $have, true)) {
                return false;
            }
        }

        $loose = self::loosen($quote);
        $share = function (string $text) use ($loose): ?bool {
            $words = array_values(array_unique(array_filter(
                preg_split('/[^\p{L}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [],
                fn ($word) => mb_strlen($word) >= 3,
            )));
            if ($words === []) {
                return null;
            }
            $found = count(array_filter($words, fn ($word) => str_contains($loose, $word)));

            return $found / count($words) >= self::WORD_SHARE;
        };

        if (in_array($value, ['yes', 'true', 'y'], true)) {
            return $share(self::normalize($attribute)) ?? true;
        }
        if (in_array($value, ['no', 'false', 'n', 'none'], true)) {
            return (bool) preg_match('/\b(no|not|non|none|without|never|n\/a)\b/u', $quote) && ($share(self::normalize($attribute)) ?? true);
        }
        if ($numbers !== []) {
            return true; // the numbers carry the value; words around them ("up to", "on metal") are checked by the quote match
        }

        return $share($value) ?? false;
    }

    /** The unit (without spaces and degree signs) is in the quote. */
    public static function holdsUnit(string $looseQuote, ?string $unit): bool
    {
        $unit = str_replace('°', '', self::loosen(self::normalize((string) $unit)));
        if ($unit === '') {
            return true;
        }

        return str_contains(str_replace('°', '', $looseQuote), $unit);
    }

    /**
     * The numbers in a normalised text, as plain strings: thousands commas
     * out, a decimal comma read as a point, no leading or trailing zeros, no sign.
     *
     * @return list<string>
     */
    public static function numbers(string $text): array
    {
        $text = preg_replace('/(?<=\d),(?=\d{3}(?!\d))/', '', $text) ?? $text;
        $text = preg_replace('/(?<=\d),(?=\d)/', '.', $text) ?? $text;
        preg_match_all('/\d+(?:\.\d+)?/', $text, $m);

        return array_values(array_unique(array_map(function (string $n) {
            if (str_contains($n, '.')) {
                $n = rtrim(rtrim($n, '0'), '.');
            }
            $n = ltrim($n, '0');

            return $n === '' || $n[0] === '.' ? '0'.$n : $n;
        }, $m[0])));
    }
}
