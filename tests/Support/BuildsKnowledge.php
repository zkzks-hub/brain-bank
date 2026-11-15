<?php

namespace Tests\Support;

use App\Catalog\Sources;
use App\Models\Card;
use App\Models\CatalogExport;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogSource;
use App\Models\Extraction;
use App\Models\Statement;
use App\Models\Tenant;

/** Product families, sources, verified statements and cards for knowledge tests, without AI. */
trait BuildsKnowledge
{
    protected function family(Tenant $company, array $products, string $slug = 'tags'): CatalogFamily
    {
        $export = CatalogExport::query()->create([
            'tenant_id' => $company->id, 'export_key' => 'key-'.$slug.'-'.$company->id, 'family_slug' => $slug, 'family_name' => ucfirst($slug),
            'status' => 'complete', 'chunks_expected' => 1, 'chunks_received' => 1, 'items_expected' => count($products), 'items_received' => count($products),
            'completed_at' => now(),
        ]);
        foreach ($products as $siteId => [$title, $sku]) {
            CatalogItem::query()->create(['tenant_id' => $company->id, 'catalog_export_id' => $export->id, 'chunk' => 1, 'site_id' => $siteId,
                'kind' => 'product', 'sku' => $sku, 'title' => $title, 'status' => 'publish', 'url' => "http://rfid.local/p/{$siteId}/", 'fields_sha256' => str_repeat('a', 64)]);
        }

        return CatalogFamily::query()->create(['tenant_id' => $company->id, 'slug' => $slug, 'name' => ucfirst($slug),
            'current_export_id' => $export->id, 'latest_export_id' => $export->id]);
    }

    protected function source(Tenant $company, int $siteId, string $kind, string $url, string $origin = 'site', bool $store = true): CatalogSource
    {
        $source = CatalogSource::query()->create(['tenant_id' => $company->id, 'site_id' => $siteId, 'kind' => $kind, 'origin' => $origin,
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => (string) parse_url($url, PHP_URL_HOST), 'status' => 'waiting']);
        if ($store) {
            Sources::store($source, "copy of {$url}", 'text/plain', $origin === 'site' ? 'site' : 'fetch');
        }

        return $source->refresh();
    }

    protected function said(CatalogSource $source, string $attribute, string $value, ?string $unit = null, string $kind = 'spec'): void
    {
        $reading = Extraction::query()->firstOrCreate(
            ['tenant_id' => $source->tenant_id, 'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id],
            ['site_id' => $source->site_id, 'status' => 'done'],
        );
        Statement::query()->create([
            'tenant_id' => $source->tenant_id, 'extraction_id' => $reading->id, 'site_id' => $source->site_id,
            'catalog_source_id' => $source->id, 'catalog_snapshot_id' => $source->latest_snapshot_id, 'part' => 1,
            'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
            'quote' => trim("{$attribute}: {$value} ".($unit ?? '')), 'result' => 'verified', 'match_kind' => 'exact',
        ]);
    }

    protected function draftCard(CatalogFamily $family, string $topic, string $statement, array $extra = []): Card
    {
        return Card::query()->forceCreate($extra + [
            'tenant_id' => $family->tenant_id, 'catalog_family_id' => $family->id, 'card_key' => hash('sha256', $family->id.$statement),
            'kind' => 'draft', 'topic' => $topic, 'lane' => 3, 'question' => 'not_for', 'statement' => $statement, 'status' => 'open',
            'signature' => str_repeat('b', 64), 'opened_at' => now(),
        ]);
    }
}
