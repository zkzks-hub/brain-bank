<?php

namespace App\Knowledge;

/**
 * Cutting a source text into the parts a reading sends, one AI request each
 * (docs/KNOWLEDGE.md "Parts"). No AI. A part ends at a page, a paragraph, a
 * line or a sentence when one is near its end, and the next part repeats the
 * last OVERLAP characters, so a spec table cut in two is still read whole
 * once. A long source (a catalog of many products) is read only in the parts
 * that name the product, at most MAX_PARTS, and the reading is marked partial.
 */
final class Parts
{
    /** About 3,000 tokens of text: the answer stays well inside one request's time limit. */
    public const SIZE = 12_000;

    public const OVERLAP = 400;

    public const MAX_PARTS = 6;

    /**
     * Byte ranges of the parts, in order.
     *
     * @return list<array{0: int, 1: int}> [start, length]
     */
    public static function split(string $text, int $size = self::SIZE, int $overlap = self::OVERLAP): array
    {
        $length = strlen($text);
        if ($length <= $size) {
            return $length === 0 ? [] : [[0, $length]];
        }
        $parts = [];
        $start = 0;
        while ($start < $length) {
            $end = min($length, $start + $size);
            if ($end < $length) {
                $end = self::boundary($text, $start, $end);
            }
            $parts[] = [$start, $end - $start];
            if ($end >= $length) {
                break;
            }
            $start = self::utf8Start($text, max($start + 1, $end - $overlap));
        }

        return $parts;
    }

    /**
     * The parts to read for a product: all when there are few, else the ones
     * that name it most (its code counts most), in their order in the text.
     *
     * @param  list<array{0: int, 1: int}>  $parts
     * @return array{0: list<array{0: int, 1: int}>, 1: bool} the parts, and whether some were left out
     */
    public static function choose(string $text, array $parts, ?string $code, string $name, int $max = self::MAX_PARTS): array
    {
        if (count($parts) <= $max) {
            return [$parts, false];
        }
        $code = QuoteCheck::normalize((string) $code);
        $words = array_values(array_unique(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', QuoteCheck::normalize($name), -1, PREG_SPLIT_NO_EMPTY) ?: [],
            fn ($word) => mb_strlen($word) >= 4,
        )));

        $scores = [];
        foreach ($parts as $i => [$start, $len]) {
            $piece = QuoteCheck::normalize(substr($text, $start, $len));
            $score = $code !== '' && mb_strlen($code) >= 3 ? 10 * substr_count($piece, $code) : 0;
            foreach ($words as $word) {
                $score += min(5, substr_count($piece, $word));
            }
            $scores[$i] = $score;
        }
        // Highest score first; the earlier part on a tie. With no mention anywhere, the first parts.
        uksort($scores, fn ($a, $b) => [$scores[$b], $a] <=> [$scores[$a], $b]);
        $keep = array_slice(array_keys($scores), 0, $max);
        sort($keep);

        return [array_map(fn ($i) => $parts[$i], $keep), true];
    }

    /** The text of one part, as the model gets it: pages apart by a blank line. */
    public static function text(string $text, array $part): string
    {
        return trim(str_replace("\f", "\n\n", substr($text, $part[0], $part[1])));
    }

    private static function boundary(string $text, int $start, int $end): int
    {
        $window = substr($text, $start, $end - $start);
        $floor = (int) (strlen($window) * 0.75);
        foreach (["\f", "\n\n", "\n", '. '] as $mark) {
            $at = strrpos($window, $mark);
            if ($at !== false && $at >= $floor) {
                return $start + $at + strlen($mark);
            }
        }

        return self::utf8Start($text, $end);
    }

    /** Move back to the start of a UTF-8 character. */
    private static function utf8Start(string $text, int $at): int
    {
        while ($at > 0 && $at < strlen($text) && (ord($text[$at]) & 0xC0) === 0x80) {
            $at--;
        }

        return $at;
    }
}
