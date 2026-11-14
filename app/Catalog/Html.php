<?php

namespace App\Catalog;

/**
 * Small, forgiving HTML checks for stored product text (docs/CATALOG.md).
 * Not a validator: it reports what breaks a page or a parser in practice
 * (a tag never closed, a closing tag with no opening one, tags closed in the
 * wrong order, a tag cut off before its ">"), and stays quiet about end tags
 * HTML lets you leave out (p, li, td and the like).
 */
class Html
{
    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'param', 'source', 'track', 'wbr'];

    private const OPTIONAL_END = ['p', 'li', 'dt', 'dd', 'tr', 'td', 'th', 'thead', 'tbody', 'tfoot', 'option', 'optgroup', 'colgroup', 'caption', 'rp', 'rt'];

    /** True when the text holds something that looks like a tag. */
    public static function hasTags(string $text): bool
    {
        return (bool) preg_match('/<\/?[a-z][a-z0-9:-]*[\s>\/]/i', $text);
    }

    /**
     * Problems found, in order: [message, byte offset].
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function problems(string $html): array
    {
        // Comments, scripts and styles are not markup to check; blank them so offsets stay true.
        $html = preg_replace_callback('/<!--.*?(-->|$)|<(script|style)\b.*?(<\/\2\s*>|$)/is', fn ($m) => str_repeat(' ', strlen($m[0])), $html) ?? $html;

        $problems = [];
        if (preg_match_all('/<([a-z][a-z0-9:-]*)\b[^<>]*(?=<|$)/i', $html, $cut, PREG_OFFSET_CAPTURE)) {
            foreach ($cut[0] as $i => [, $offset]) {
                $problems[] = ['<'.strtolower($cut[1][$i][0]).' is cut off before its ">"', $offset];
            }
        }

        preg_match_all('/<(\/?)([a-z][a-z0-9:-]*)\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*?(\/?)>/i', $html, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $stack = []; // [name, offset]
        foreach ($tags as $tag) {
            $offset = $tag[0][1];
            $name = strtolower($tag[2][0]);
            if (in_array($name, self::VOID, true) || $tag[3][0] === '/') {
                continue;
            }
            if ($tag[1][0] === '') {
                $stack[] = [$name, $offset];

                continue;
            }
            $at = null;
            for ($i = count($stack) - 1; $i >= 0; $i--) {
                if ($stack[$i][0] === $name) {
                    $at = $i;
                    break;
                }
            }
            if ($at === null) {
                $problems[] = ["</{$name}> has no opening tag", $offset];

                continue;
            }
            foreach (array_slice($stack, $at + 1) as [$open]) {
                if (! in_array($open, self::OPTIONAL_END, true)) {
                    $problems[] = ["</{$name}> closes before <{$open}> is closed", $offset];
                    break;
                }
            }
            $stack = array_slice($stack, 0, $at);
        }
        foreach ($stack as [$open, $offset]) {
            if (! in_array($open, self::OPTIONAL_END, true)) {
                $problems[] = ["<{$open}> is never closed", $offset];
            }
        }
        usort($problems, fn ($a, $b) => $a[1] <=> $b[1]);

        return $problems;
    }

    /** Plain text: tags out, entities decoded, white space collapsed. */
    public static function text(string $html): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br', '</p', '</td', '</th', '</li'], [' <br', ' </p', ' </td', ' </th', ' </li'], $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $text) ?? $text);
    }

    /** About $length characters of $text around a byte offset, on one line. */
    public static function around(string $text, int $offset, int $length = 140): string
    {
        $start = max(0, $offset - intdiv($length, 3));
        $piece = mb_strcut($text, $start, $length * 2, 'UTF-8');
        $piece = trim(preg_replace('/\s+/u', ' ', $piece) ?? $piece);

        return ($start > 0 ? '…' : '').mb_substr($piece, 0, $length).(mb_strlen($piece) > $length || $start + $length * 2 < strlen($text) ? '…' : '');
    }
}
