<?php

namespace App\Catalog;

use App\Models\ActivityEntry;
use App\Models\CatalogDefect;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogItemBody;
use Illuminate\Support\Facades\DB;

/**
 * Step 1 of the pipeline (architecture doc section 6): list the family's
 * products and record every data defect, with plain rules (Checks) and no
 * model. Reads the family's current export and writes its defects again from
 * scratch, so running it twice gives the same report.
 */
class Reconcile
{
    /** Products read per round, with their fields. */
    private const BATCH = 50;

    public static function run(CatalogFamily $family): CatalogFamily
    {
        $exportId = $family->current_export_id;
        if (! $exportId) {
            $family->forceFill(['check_status' => null])->save();

            return $family;
        }
        $family->forceFill(['check_status' => 'running', 'check_error' => null])->save();
        $tenant = $family->tenant_id;

        DB::table('catalog_defects')->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)->delete();

        $lastId = 0;
        do {
            $items = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $exportId)
                ->where('id', '>', $lastId)->orderBy('id')->limit(self::BATCH)->get();
            if ($items->isEmpty()) {
                break;
            }
            $bodies = CatalogItemBody::query()->where('tenant_id', $tenant)->whereIn('catalog_item_id', $items->modelKeys())
                ->get()->keyBy('catalog_item_id');
            $rows = [];
            foreach ($items as $item) {
                $fields = $bodies[$item->id]?->fields ?? [];
                foreach (Checks::item($item->only(['title', 'sku', 'status']), is_array($fields) ? $fields : []) as $defect) {
                    $rows[] = $defect + ['tenant_id' => $tenant, 'catalog_export_id' => $exportId, 'catalog_item_id' => $item->id, 'site_id' => $item->site_id];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('catalog_defects')->insert($chunk);
            }
            $lastId = $items->last()->id;
        } while ($items->count() === self::BATCH);

        $family->forceFill(['check_status' => 'done', 'checked_export_id' => $exportId, 'checked_at' => now()])->save();
        self::duplicateCodes($tenant);
        $family->refresh();

        ActivityEntry::record('catalog.family_checked', $family->tenant, $family, after: [
            'family' => $family->name, 'products' => $family->currentExport?->items_received, 'defects' => $family->defects,
        ], kind: 'system');

        return $family;
    }

    /**
     * Duplicate codes across the company's whole catalog: the same code
     * (ignoring case and outer spaces) on more than one product, in the
     * current export of every checked family. Written again for all of them,
     * so a code shared with another family shows in both reports.
     */
    public static function duplicateCodes(int $tenant): void
    {
        $families = CatalogFamily::query()->where('tenant_id', $tenant)->where('check_status', 'done')
            ->whereColumn('checked_export_id', 'current_export_id')->get();
        $exports = $families->pluck('current_export_id')->all();
        $names = $families->pluck('name', 'current_export_id');

        DB::transaction(function () use ($tenant, $exports, $names) {
            DB::table('catalog_defects')->where('tenant_id', $tenant)->whereIn('catalog_export_id', $exports ?: [0])
                ->where('kind', 'duplicate_code')->delete();
            if (! $exports) {
                return;
            }

            $byCode = [];
            CatalogItem::query()->where('tenant_id', $tenant)->whereIn('catalog_export_id', $exports)->whereNotNull('sku')
                ->select(['id', 'catalog_export_id', 'site_id', 'sku', 'title'])->orderBy('id')
                ->chunkById(1000, function ($items) use (&$byCode) {
                    foreach ($items as $item) {
                        $code = mb_strtolower(trim($item->sku));
                        if ($code !== '') {
                            $byCode[$code][] = $item;
                        }
                    }
                });

            $rows = [];
            foreach ($byCode as $items) {
                $products = collect($items)->groupBy('site_id'); // one product can sit in two families
                if ($products->count() < 2) {
                    continue;
                }
                foreach ($items as $item) {
                    $others = $products->except($item->site_id)->map(fn ($same) => $same->first());
                    $list = $others->take(5)->map(function ($other) use ($item, $names) {
                        $where = $other->catalog_export_id !== $item->catalog_export_id ? ' in '.$names[$other->catalog_export_id] : '';

                        return ($other->title !== '' ? $other->title : '(no title)')." (#{$other->site_id}{$where})";
                    })->implode(', ');
                    $more = $others->count() > 5 ? ' and '.($others->count() - 5).' more' : '';
                    $rows[] = [
                        'tenant_id' => $tenant, 'catalog_export_id' => $item->catalog_export_id, 'catalog_item_id' => $item->id,
                        'site_id' => $item->site_id, 'kind' => 'duplicate_code', 'field' => 'sku',
                        'detail' => mb_substr("Code {$item->sku} is also on {$others->count()} other ".($others->count() === 1 ? 'product' : 'products').": {$list}{$more}.", 0, 500),
                        'sample' => null,
                    ];
                }
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('catalog_defects')->insert($chunk);
            }
        });

        foreach ($families as $family) {
            self::summarise($family);
        }
    }

    /** Totals of the family's report, for the lists. */
    public static function summarise(CatalogFamily $family): void
    {
        $base = DB::table('catalog_defects')->where('tenant_id', $family->tenant_id)->where('catalog_export_id', $family->checked_export_id);
        $counts = (clone $base)->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind')->map(fn ($n) => (int) $n);
        $ordered = array_filter(array_map(fn ($kind) => $counts[$kind] ?? 0, array_combine(array_keys(CatalogDefect::KINDS), array_keys(CatalogDefect::KINDS))));

        $family->forceFill([
            'defects' => array_sum($ordered),
            'products_with_defects' => (int) (clone $base)->distinct()->count('catalog_item_id'),
            'defect_counts' => $ordered,
        ])->save();
    }
}
