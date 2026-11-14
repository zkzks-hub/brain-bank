<?php

namespace App\Catalog;

/**
 * The checks on one product, as the site sent it (docs/CATALOG.md). Plain
 * rules and patterns, no model: the same fields always give the same report.
 * Duplicate codes need the whole catalog and are found in Reconcile.
 *
 * Each defect: ['kind' => ..., 'field' => ..., 'detail' => ..., 'sample' => ...].
 */
class Checks
{
    /** A product linked to at least this many terms of one taxonomy was most likely tagged by a script. */
    public const TERMS_LIMIT = 15;

    /** ACF types that hold no value of their own. */
    private const LAYOUT_TYPES = ['tab', 'message', 'accordion', 'group', 'repeater', 'flexible_content', 'clone', 'separator'];

    /** ACF types whose value is an id, a flag or a link, not a spec to compare. */
    private const NOT_SPECS = ['true_false', 'image', 'file', 'gallery', 'relationship', 'post_object', 'taxonomy', 'user', 'link', 'page_link', 'url', 'oembed'];

    /** Leftover markup: label => pattern. */
    private const LEFTOVERS = [
        'Word formatting' => '/class\s*=\s*["\']?Mso|<\/?o:p\b|<\/?w:[a-z]|mso-[a-z-]+\s*:/i',
        'Page-builder shortcode' => '/\[\/?(?:vc_|et_pb_|fusion_|cs_|av_|mk_|ux_|themify_|tatsu_|tm_pb_)[a-z_]*[\s\]]/i',
        'Inline font or colour style' => '/\sstyle\s*=\s*["\'][^"\']*(?:font-family|font-size|color\s*:|background(?:-color)?\s*:)/i',
        '<font> tag' => '/<\/?font\b/i',
        'Script or style in the text' => '/<(?:script|style)\b/i',
        'HTML shown as text' => '/&lt;\/?(?:p|div|span|br|strong|b|em|i|ul|ol|li|table|tr|td|h[1-6]|a)\b/i',
        'Doubled entity' => '/&amp;(?:nbsp|amp|lt|gt|quot|#\d+);/i',
        'Escaped line break' => '/\\\\r\\\\n|\\\\n(?=\s|<|[A-Z])/',
        'Empty paragraphs' => '/(?:<p\b[^>]*>(?:\s|&nbsp;|\x{00a0}|<br\s*\/?>)*<\/p>\s*){2,}/iu',
        'Leftover comment' => '/<!--(?!\s*\/?wp:)(?!\s*more\b)(?!\s*nextpage\b)/i',
        'Markdown' => '/\*\*[^*\n<>]{2,80}\*\*|(?:^|\n|>)\s*#{1,6}\s+\S/',
        'Placeholder text' => '/lorem ipsum|\bTBD\b|\bTODO\b|\bXXX+\b|\[insert\b/i',
    ];

    /** @return list<array{kind: string, field: ?string, detail: string, sample: ?string}> */
    public static function item(array $item, array $fields): array
    {
        $defects = [];
        $add = function (string $kind, ?string $field, string $detail, ?string $sample = null) use (&$defects) {
            $defects[] = ['kind' => $kind, 'field' => $field, 'detail' => mb_substr($detail, 0, 500), 'sample' => $sample];
        };

        $meta = is_array($fields['meta'] ?? null) ? $fields['meta'] : [];
        $acf = is_array($fields['acf_fields'] ?? null) ? $fields['acf_fields'] : [];
        $woo = is_array($fields['woocommerce'] ?? null) ? $fields['woocommerce'] : null;
        $content = is_string($fields['content'] ?? null) ? $fields['content'] : '';
        $excerpt = is_string($fields['excerpt'] ?? null) ? $fields['excerpt'] : '';

        // Missing fields.
        if (trim((string) ($item['title'] ?? '')) === '') {
            $add('missing', 'title', 'No product name.');
        }
        if (trim((string) ($item['sku'] ?? '')) === '') {
            $add('missing', 'sku', 'No product code.');
        }
        if (Html::text($content) === '' && Html::text($excerpt) === '') {
            $add('missing', 'content', 'No description: the content and the short description are both empty.');
        }
        $image = (int) ($woo['image_id'] ?? 0) ?: (int) (is_scalar($meta['_thumbnail_id'] ?? null) ? $meta['_thumbnail_id'] : 0);
        if (! $image) {
            $add('missing', 'image', 'No product image.');
        }
        $pdfs = array_filter((array) ($fields['pdf_links'] ?? []));
        foreach ((array) ($fields['attachments'] ?? []) as $file) {
            if (is_array($file) && ($file['mime'] ?? '') === 'application/pdf') {
                $pdfs[] = $file['url'] ?? 'pdf';
            }
        }
        if (! $pdfs) {
            $add('missing', 'datasheet', 'No datasheet: no PDF is linked in the text or attached to the product.');
        }
        $empty = [];
        foreach ($acf as $name => $field) {
            if (! is_array($field) || in_array($field['type'] ?? '', self::LAYOUT_TYPES, true) || ! array_key_exists($name, $meta)) {
                continue;
            }
            $value = $meta[$name];
            if ($value === null || $value === '' || $value === [] || (is_string($value) && Html::text($value) === '')) {
                $empty[] = ($field['label'] ?? '') !== '' ? $field['label'] : $name;
            }
        }
        if ($empty) {
            $add('missing', 'acf', count($empty).' empty spec '.(count($empty) === 1 ? 'field' : 'fields').': '.implode(', ', $empty).'.');
        }

        // Broken HTML and leftover markup, in the content, the short description and text meta.
        foreach (self::texts($content, $excerpt, $meta, $acf) as $field => [$label, $text]) {
            if (Html::hasTags($text)) {
                $problems = Html::problems($text);
                if ($problems) {
                    $first = array_slice(array_unique(array_column($problems, 0)), 0, 3);
                    $add('broken_html', $field, $label.': '.count($problems).' '.(count($problems) === 1 ? 'problem' : 'problems').': '.implode('; ', $first).'.',
                        Html::around($text, $problems[0][1]));
                }
            }
            $found = [];
            $sample = null;
            foreach (self::LEFTOVERS as $name => $pattern) {
                if ($n = preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE)) {
                    $found[] = $n > 1 ? "{$name} ({$n})" : $name;
                    $sample ??= Html::around($text, $m[0][0][1]);
                }
            }
            if ($found) {
                $add('leftover_markup', $field, $label.': '.implode(', ', $found).'.', $sample);
            }
        }

        // Contradictory values.
        foreach (self::contradictions($content, $meta, $acf, $woo) as [$field, $detail]) {
            $add('contradiction', $field, $detail);
        }

        // A product tagged with (nearly) every term of a taxonomy.
        foreach ((array) ($fields['terms'] ?? []) as $taxonomy => $terms) {
            if (is_array($terms) && count($terms) >= self::TERMS_LIMIT) {
                $add('terms', 'terms.'.$taxonomy, 'Linked to '.count($terms)." terms of {$taxonomy}. Most likely added by a script, not chosen for this product.");
            }
        }

        // Values the connector had to cut to stay under the size limit.
        if ($cut = array_values(array_filter((array) ($fields['truncated'] ?? []), 'is_string'))) {
            $add('cut', implode(', ', array_slice($cut, 0, 5)), 'Cut by the connector to fit the size limit: '.implode(', ', $cut).'. These values were checked only in part.');
        }

        return $defects;
    }

    /**
     * Text fields worth checking: key => [label, text].
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function texts(string $content, string $excerpt, array $meta, array $acf): array
    {
        $texts = ['content' => ['Content', $content], 'excerpt' => ['Short description', $excerpt]];
        foreach ($meta as $key => $value) {
            // Underscore meta is the site's own bookkeeping (builder data, ACF keys, Woo internals).
            if (! is_string($value) || $value === '' || str_starts_with((string) $key, '_') || in_array($value[0], ['{', '['], true)) {
                continue;
            }
            $label = is_array($acf[$key] ?? null) && ($acf[$key]['label'] ?? '') !== '' ? $acf[$key]['label'] : $key;
            $texts['meta.'.$key] = [$label, $value];
        }

        return array_filter($texts, fn ($t) => $t[1] !== '');
    }

    /**
     * Specs stated more than once with different values: an ACF field, a
     * WooCommerce attribute, a row of a table in the content or a
     * "Name: value" list line, under the same name. Plus prices and stock
     * that disagree with themselves.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function contradictions(string $content, array $meta, array $acf, ?array $woo): array
    {
        $said = []; // normalised name => list of [shown name, value, where]
        $note = function (string $name, $value, string $where) use (&$said) {
            if (! is_scalar($value)) {
                return;
            }
            $value = Html::text((string) $value);
            $key = self::name($name);
            if ($value === '' || $key === '' || mb_strlen($value) > 160) {
                return;
            }
            $said[$key][] = [trim($name), $value, $where];
        };

        foreach ($acf as $name => $field) {
            if (is_array($field) && array_key_exists($name, $meta) && ! in_array($field['type'] ?? '', [...self::LAYOUT_TYPES, ...self::NOT_SPECS], true)) {
                $note(($field['label'] ?? '') !== '' ? $field['label'] : $name, $meta[$name], 'spec field');
            }
        }
        foreach ((array) ($woo['attributes'] ?? []) as $key => $attribute) {
            if (is_array($attribute) && empty($attribute['variation'])) {
                $note((string) ($attribute['label'] ?? $key), implode(', ', array_filter((array) ($attribute['values'] ?? []), 'is_scalar')), 'attribute');
            }
        }
        if (preg_match_all('/<tr\b[^>]*>\s*<t[hd]\b[^>]*>(.*?)<\/t[hd]>\s*<t[hd]\b[^>]*>(.*?)<\/t[hd]>\s*<\/tr>/is', $content, $rows, PREG_SET_ORDER)) {
            foreach ($rows as $row) {
                $note(rtrim(Html::text($row[1]), ': '), $row[2], 'table in the content');
            }
        }
        if (preg_match_all('/<li\b[^>]*>\s*(?:<(?:strong|b)>)?\s*([A-Za-z][^:<>]{1,40}?)\s*:\s*(?:<\/(?:strong|b)>)?\s*(.+?)<\/li>/is', $content, $lines, PREG_SET_ORDER)) {
            foreach ($lines as $line) {
                $note($line[1], $line[2], 'list in the content');
            }
        }

        $found = [];
        foreach ($said as $key => $statements) {
            $values = [];
            foreach ($statements as [$shown, $value, $where]) {
                $values[self::value($value)] ??= [$shown, $value, $where];
            }
            if (count($values) < 2 || ! self::differ(array_keys($values))) {
                continue;
            }
            $parts = array_map(fn ($s) => "{$s[1]} ({$s[2]})", array_slice(array_values($values), 0, 4));
            $found[] = ['spec.'.$key, array_values($values)[0][0].': '.implode(' / ', $parts).'.'];
        }

        if ($woo) {
            $regular = $woo['regular_price'] ?? '';
            $sale = $woo['sale_price'] ?? '';
            if (is_numeric($regular) && is_numeric($sale) && (float) $sale >= (float) $regular) {
                $found[] = ['price', "Sale price {$sale} is not below the regular price {$regular}."];
            }
            if (! empty($woo['manage_stock']) && is_numeric($woo['stock_quantity'] ?? null) && $woo['stock_quantity'] > 0 && ($woo['stock_status'] ?? '') === 'outofstock') {
                $found[] = ['stock', "Marked out of stock with {$woo['stock_quantity']} in stock."];
            }
        }

        return $found;
    }

    /** A spec name for comparing: "Operating Temp." and "operating temp" are the same. */
    private static function name(string $name): string
    {
        $name = mb_strtolower(Html::text($name));
        $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name) ?? $name;

        return trim($name);
    }

    /** A value for comparing: case, spaces, degree signs and dash styles do not count. */
    private static function value(string $value): string
    {
        $value = mb_strtolower($value);
        $value = str_replace(['–', '—', '−', '~', '°', 'º', ' to '], ['-', '-', '-', '-', '', '', '-'], $value);

        return preg_replace('/\s+/u', '', $value) ?? $value;
    }

    /**
     * Two normalised values disagree when their numbers differ, or, when
     * neither has numbers, neither contains the other.
     */
    private static function differ(array $values): bool
    {
        $numbers = fn (string $v) => preg_match_all('/\d+(?:[.,]\d+)?/', $v, $m) ? array_map(fn ($n) => (float) str_replace(',', '.', $n), $m[0]) : [];
        foreach ($values as $i => $a) {
            foreach (array_slice($values, $i + 1) as $b) {
                $na = $numbers((string) $a);
                $nb = $numbers((string) $b);
                if ($na || $nb) {
                    if ($na != $nb) {
                        return true;
                    }
                } elseif (! str_contains((string) $a, (string) $b) && ! str_contains((string) $b, (string) $a)) {
                    return true;
                }
            }
        }

        return false;
    }
}
