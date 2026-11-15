<?php

namespace App\Advisor;

use App\Knowledge\Testing;
use App\Publishing\PublicCopy;
use Illuminate\Database\Query\Builder;

/**
 * What the advisor may answer from (architecture doc section 9, step 2):
 * the company's public copy only, read from the public database. In code, no
 * AI: the product families the question is about, then the public facts of
 * their products scored by the question's words and product codes.
 *
 * Never reads the core database: the advisor cannot see internal knowledge
 * even by mistake (AdvisorTest checks every query of a turn).
 */
final class Retrieval
{
    /** Facts sent to the model at most. */
    public const MAX_FACTS = 30;

    /** Products sent to the model at most. */
    public const MAX_PRODUCTS = 12;

    /** Public facts read for one turn at most (the scoring runs in PHP). */
    public const CANDIDATES_MAX = 4000;

    /** Families one answer covers at most. */
    public const MAX_FAMILIES = 2;

    /** Product codes taken from one question at most. */
    private const CODES_MAX = 10;

    /**
     * The families the question names: by a product code of theirs (10 points
     * a product) or words of their name (2 a word); the best one, and the
     * next when it scores at least half as well.
     *
     * @return list<string> family names
     */
    public static function families(int $tenant, string $question): array
    {
        $all = self::allFamilies($tenant);
        if ($all === []) {
            return [];
        }
        $score = [];
        foreach (self::codes($question) === [] ? [] : self::db()->table('public_entities')->where('tenant_id', $tenant)
            ->where('facts', '>', 0)->whereIn('sku', self::codes($question))->get(['families']) as $row) {
            foreach (self::names($row->families) as $name) {
                $score[$name] = ($score[$name] ?? 0) + 10;
            }
        }
        $words = Testing::tokens($question);
        foreach ($words === [] ? [] : $all as $name) {
            $hit = count(array_intersect($words, Testing::tokens($name)));
            if ($hit > 0) {
                $score[$name] = ($score[$name] ?? 0) + 2 * $hit;
            }
        }
        if ($score === []) {
            return [];
        }
        arsort($score);
        $best = reset($score);

        return array_slice(array_map('strval', array_keys(array_filter($score, fn (int $s) => $s * 2 >= $best))), 0, self::MAX_FAMILIES);
    }

    /** @return list<string> the names of the families that have products in the public copy */
    public static function allFamilies(int $tenant): array
    {
        $names = [];
        foreach (self::db()->table('public_entities')->where('tenant_id', $tenant)->where('facts', '>', 0)->distinct()->pluck('families') as $json) {
            foreach (self::names($json) as $name) {
                $names[$name] = true;
            }
        }
        $names = array_map('strval', array_keys($names));
        sort($names);

        return $names;
    }

    /**
     * The facts and products for one answer, numbered f1.. and p1.. in the
     * order the model sees them. $context: the conversation's previous
     * question, scored at half weight (follow-ups).
     *
     * @param  list<string>  $families  empty: the whole public copy
     * @return array{facts: list<array{ref: string, fact_id: int, site_id: int, product: string, attribute: string, value: string, label: string, text: string}>,
     *               products: list<array{ref: string, site_id: int, title: string, code: ?string, url: ?string}>}
     */
    public static function sources(int $tenant, array $families, string $question, string $context = ''): array
    {
        $entities = self::db()->table('public_entities')->where('tenant_id', $tenant)->where('facts', '>', 0)
            ->when($families !== [], fn (Builder $q) => $q->where(function (Builder $w) use ($families) {
                foreach ($families as $name) {
                    $w->orWhereJsonContains('families', $name);
                }
            }))
            ->orderBy('id')->limit(self::CANDIDATES_MAX)
            ->get(['site_id', 'title', 'sku', 'url'])->keyBy('site_id');
        if ($entities->isEmpty()) {
            return ['facts' => [], 'products' => []];
        }

        $words = Testing::tokens($question);
        $earlier = array_values(array_diff(Testing::tokens($context), $words));
        // Products the question names by code; those the previous question named only lift their facts (a follow-up may change the subject).
        $codes = array_map('mb_strtolower', self::codes($question));
        $earlierCodes = array_map('mb_strtolower', self::codes($context));
        $named = [];
        $earlierNamed = [];
        foreach ($entities as $id => $entity) {
            $sku = mb_strtolower((string) $entity->sku);
            if ($sku !== '' && in_array($sku, $codes, true)) {
                $named[(int) $id] = true;
            } elseif ($sku !== '' && in_array($sku, $earlierCodes, true)) {
                $earlierNamed[(int) $id] = true;
            }
        }

        $scored = [];
        foreach ($entities->keys()->chunk(500) as $chunk) {
            $rows = self::db()->table('public_facts')->where('tenant_id', $tenant)->whereIn('site_id', $chunk->all())
                ->orderBy('id')->limit(self::CANDIDATES_MAX - count($scored))
                ->get(['fact_id', 'site_id', 'attribute', 'value', 'unit']);
            foreach ($rows as $row) {
                $entity = $entities[(int) $row->site_id];
                $name = self::name($entity);
                $value = self::line(trim($row->value.' '.($row->unit ?? '')));
                $facts = Testing::tokens($row->attribute.' '.$value);
                $product = Testing::tokens($name);
                $matched = 2 * count(array_intersect($words, $facts)) + count(array_intersect($words, $product));
                // The earlier question counts only next to a word of this one, so "coffee machines?" after "MT-100" finds nothing.
                $score = $matched === 0 ? 0 : $matched + intdiv(count(array_intersect($earlier, $facts)) + count(array_intersect($earlier, $product)), 2)
                    + (isset($earlierNamed[(int) $row->site_id]) ? 2 : 0);
                $score += isset($named[(int) $row->site_id]) ? 3 : 0;
                $scored[] = ['score' => $score, 'fact_id' => (int) $row->fact_id, 'site_id' => (int) $row->site_id, 'product' => $name,
                    'attribute' => self::line((string) $row->attribute), 'value' => $value];
            }
            if (count($scored) >= self::CANDIDATES_MAX) {
                break;
            }
        }

        // A question that names products by code is about those products: their facts count even when no word matches.
        $chosen = collect($scored)
            ->filter(fn (array $s) => $named === [] ? $s['score'] > 0 : isset($named[$s['site_id']]))
            ->sortBy([['score', 'desc'], ['fact_id', 'asc']])->take(self::MAX_FACTS)->values();

        $products = [];
        foreach ($chosen as $s) {
            if (! isset($products[$s['site_id']]) && count($products) < self::MAX_PRODUCTS) {
                $entity = $entities[$s['site_id']];
                $products[$s['site_id']] = ['ref' => 'p'.(count($products) + 1), 'site_id' => $s['site_id'], 'title' => self::line((string) $entity->title),
                    'code' => $entity->sku !== null && $entity->sku !== '' ? self::line((string) $entity->sku) : null, 'url' => self::url($entity->url)];
            }
        }
        $facts = [];
        foreach ($chosen as $s) {
            if (! isset($products[$s['site_id']])) {
                continue; // its product did not fit
            }
            $facts[] = ['ref' => 'f'.(count($facts) + 1), 'fact_id' => $s['fact_id'], 'site_id' => $s['site_id'], 'product' => $s['product'],
                'attribute' => $s['attribute'], 'value' => $s['value'], 'label' => $s['product'],
                'text' => mb_substr($s['product'].': '.$s['attribute'].': '.$s['value'], 0, 400)];
        }

        return ['facts' => $facts, 'products' => array_values($products)];
    }

    /** "MT-100 Mount-on-metal tag": the code first unless the title has it. */
    public static function name(object $entity): string
    {
        $sku = self::line((string) $entity->sku);
        $title = self::line((string) $entity->title);

        return $sku !== '' && ! str_contains(mb_strtolower($title), mb_strtolower($sku)) ? trim($sku.' '.$title) : ($title !== '' ? $title : $sku);
    }

    /** An address on the company's site, or null when it is not a web address. */
    public static function url(?string $url): ?string
    {
        return is_string($url) && preg_match('#^https?://[^\s"<>]+$#i', $url) && mb_strlen($url) <= 500 ? $url : null;
    }

    /** @return list<string> words with a digit, as a product code is written */
    private static function codes(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\-\.\/]*[\p{L}\p{N}]/u', $text, $m);

        return array_slice(array_values(array_unique(array_filter($m[0], fn (string $w) => preg_match('/\d/', $w) && mb_strlen($w) >= 3 && mb_strlen($w) <= 64))), 0, self::CODES_MAX);
    }

    /** @return list<string> */
    private static function names(mixed $json): array
    {
        $names = is_string($json) ? json_decode($json, true) : $json;

        return is_array($names) ? array_values(array_filter($names, fn ($n) => is_string($n) && $n !== '')) : [];
    }

    private static function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private static function db(): \Illuminate\Database\Connection
    {
        return PublicCopy::db();
    }
}
