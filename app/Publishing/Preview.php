<?php

namespace App\Publishing;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * The public preview (CEO desk, system plan 6.2; docs/DESK.md): everything
 * the public advisor may say, read from the public copy itself (the public
 * database), by product, searchable, with one tap to keep a fact internal.
 *
 * Read only: keeping a fact internal goes through FactDesk::visibility, and
 * the withdrawal takes it out of the public copy (PublicCopy::recheck).
 */
final class Preview
{
    /** Products per page; each shows all its public facts. */
    public const PER_PAGE = 15;

    /** Longest search, in characters. */
    public const MAX_QUERY = 100;

    /** Facts listed on one product at most (a product with more says so and links its search). */
    public const FACTS_MAX = 200;

    /**
     * The company's products in the public copy that match: the search in the
     * product's name or code, or in one of its facts' attributes or values;
     * the kind; the family. By name, then id (keyset pagination).
     */
    public static function products(int $tenant, string $find = '', ?string $kind = null, ?string $family = null): Builder
    {
        $like = '%'.addcslashes($find, '%_\\').'%';
        $facts = fn (Builder $q) => $q->selectRaw('1')->from('public_facts as f')
            ->whereColumn('f.tenant_id', 'public_entities.tenant_id')->whereColumn('f.site_id', 'public_entities.site_id');

        // Unqualified order columns: the keyset cursor reads them back from each row.
        return PublicCopy::db()->table('public_entities')->where('tenant_id', $tenant)->where('facts', '>', 0)
            ->when($find !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('title', 'like', $like)->orWhere('sku', 'like', $like)
                ->orWhereExists(fn (Builder $f) => $facts($f)->where(fn (Builder $m) => $m->where('f.attribute', 'like', $like)->orWhere('f.value', 'like', $like)))))
            ->when($kind !== null, fn (Builder $q) => $q->whereExists(fn (Builder $f) => $facts($f)->where('f.kind', $kind)))
            ->when($family !== null, fn (Builder $q) => $q->whereJsonContains('families', $family))
            ->select(['id', 'site_id', 'title', 'sku', 'url', 'families', 'facts'])
            ->orderBy('title')->orderBy('id');
    }

    /**
     * The public facts of these products, by product, in the order the
     * advisor's sheet shows them: kind, then attribute.
     *
     * @param  list<int>  $siteIds
     * @return Collection<int, Collection<int, object>> site id => facts
     */
    public static function facts(int $tenant, array $siteIds, ?string $kind = null): Collection
    {
        if ($siteIds === []) {
            return collect();
        }

        // At most FACTS_MAX per product, whatever the others hold.
        $ranked = PublicCopy::db()->table('public_facts')->where('tenant_id', $tenant)->whereIn('site_id', $siteIds)
            ->when($kind !== null, fn (Builder $q) => $q->where('kind', $kind))
            ->select(['fact_id', 'site_id', 'kind', 'attribute', 'value', 'unit', 'batch_number', 'published_at'])
            ->selectRaw('row_number() over (partition by site_id order by kind, attribute, fact_id) as rn');

        return PublicCopy::db()->query()->fromSub($ranked, 'r')->where('rn', '<=', self::FACTS_MAX)
            ->orderBy('site_id')->orderBy('rn')->get()
            ->groupBy(fn ($row) => (int) $row->site_id);
    }

    /** The public row of one fact of the company, or null when it is not in the public copy. */
    public static function row(int $tenant, int $factId): ?object
    {
        return PublicCopy::db()->table('public_facts')->where('tenant_id', $tenant)->where('fact_id', $factId)
            ->first(['fact_id', 'site_id', 'attribute']);
    }

    /** The product a public row belongs to, as the public copy names it. */
    public static function title(int $tenant, int $siteId): ?string
    {
        $title = PublicCopy::db()->table('public_entities')->where('tenant_id', $tenant)->where('site_id', $siteId)->value('title');

        return $title !== null ? (string) $title : null;
    }

    /** The text, escaped, with each place the search appears in it marked. */
    public static function mark(string $text, string $find): string
    {
        if ($find === '') {
            return e($text);
        }
        $parts = preg_split('/('.preg_quote($find, '/').')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return e($text);
        }
        $html = '';
        foreach ($parts as $i => $part) {
            $html .= $i % 2 === 1 ? '<mark>'.e($part).'</mark>' : e($part);
        }

        return $html;
    }
}
