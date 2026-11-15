<?php

namespace App\Http\Controllers\Connector;

use App\Http\Controllers\Controller;
use App\Jobs\CheckFamily;
use App\Jobs\FindSources;
use App\Models\ActivityEntry;
use App\Models\CatalogExport;
use App\Models\CatalogExportChunk;
use App\Models\CatalogFamily;
use App\Models\CatalogItem;
use App\Models\CatalogItemBody;
use App\Models\SiteConnector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The client site pushes a family to Brain Bank (system plan 12, docs/CONNECTOR.md):
 * start an export, send its chunks in any order (a chunk may be sent again),
 * then finish it. Every request has passed VerifyConnectorSignature.
 */
class ExportController extends Controller
{
    public const MAX_CHUNK_ITEMS = 100;

    public const MAX_ITEMS = 20000;

    public const MAX_FIELDS_BYTES = 512 * 1024;

    public const PROTOCOL = 1;

    /** Test the connection from the site. */
    public function ping(Request $request): JsonResponse
    {
        $connector = $this->connector($request);

        return response()->json([
            'ok' => true,
            'protocol' => self::PROTOCOL,
            'company' => $connector->tenant->name,
            'server_time' => time(),
            'max_chunk_items' => self::MAX_CHUNK_ITEMS,
            'max_items' => self::MAX_ITEMS,
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $connector = $this->connector($request);
        $data = $this->validated($request->json()->all(), [
            'export_key' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,36}$/'],
            'family' => ['required', 'array'],
            'family.site_id' => ['nullable', 'integer', 'min:1'],
            'family.slug' => ['required', 'string', 'max:200'],
            'family.name' => ['required', 'string', 'max:200'],
            'items' => ['required', 'integer', 'min:0', 'max:'.self::MAX_ITEMS],
            'chunks' => ['required', 'integer', 'min:0', 'max:'.self::MAX_ITEMS],
            'site_user' => ['nullable', 'string', 'max:120'],
            'site_url' => ['nullable', 'string', 'max:255'],
            'plugin_version' => ['nullable', 'string', 'max:20'],
        ]);
        $items = (int) $data['items'];
        $chunks = (int) $data['chunks'];
        if (($items === 0) !== ($chunks === 0) || $chunks > $items || $chunks < (int) ceil($items / self::MAX_CHUNK_ITEMS)) {
            return $this->error('chunk_count', 422, 'chunks must be between items / '.self::MAX_CHUNK_ITEMS.' and items, and 0 only for 0 items.');
        }

        $existing = $this->find($connector, $data['export_key']);
        if ($existing) {
            $same = $existing->family_slug === $data['family']['slug']
                && $existing->items_expected === $items && $existing->chunks_expected === $chunks;

            return $same && $existing->status !== 'failed'
                ? response()->json($this->state($existing))
                : $this->error($same ? 'export_failed' : 'export_key_taken', 409);
        }

        $export = DB::transaction(function () use ($connector, $data, $items, $chunks) {
            // A newer push of the same family replaces one still arriving.
            CatalogExport::query()->where('tenant_id', $connector->tenant_id)
                ->where('family_slug', $data['family']['slug'])->where('status', 'receiving')
                ->lockForUpdate()->get()
                ->each(fn (CatalogExport $old) => self::fail($old, 'A newer export of the family started.', 'connector'));

            $export = CatalogExport::create([
                'tenant_id' => $connector->tenant_id,
                'export_key' => $data['export_key'],
                'family_site_id' => $data['family']['site_id'] ?? null,
                'family_slug' => $data['family']['slug'],
                'family_name' => $data['family']['name'],
                'status' => 'receiving',
                'chunks_expected' => $chunks,
                'chunks_received' => 0,
                'items_expected' => $items,
                'items_received' => 0,
                'site_user' => $data['site_user'] ?? null,
                'site_url' => $data['site_url'] ?? null,
                'plugin_version' => $data['plugin_version'] ?? null,
            ]);
            CatalogFamily::started($export);

            return $export;
        });

        return response()->json($this->state($export), 201);
    }

    /** Where an export stands, so the site can resume after an interruption. */
    public function show(Request $request, string $key): JsonResponse
    {
        $export = $this->find($this->connector($request), $key);

        return $export ? response()->json($this->state($export)) : $this->error('unknown_export', 404);
    }

    public function chunk(Request $request, string $key, int $number): JsonResponse
    {
        $connector = $this->connector($request);
        $export = $this->find($connector, $key);
        if (! $export) {
            return $this->error('unknown_export', 404);
        }
        if ($number < 1 || $number > $export->chunks_expected) {
            return $this->error('chunk_number', 422);
        }

        $body = $request->getContent();
        $hash = hash('sha256', $body);
        $data = $this->validated($request->json()->all(), [
            'items' => ['required', 'array', 'min:1', 'max:'.self::MAX_CHUNK_ITEMS],
            'items.*' => ['required', 'array'],
            'items.*.site_id' => ['required', 'integer', 'min:1'],
            'items.*.kind' => ['required', 'string', 'regex:/^[a-z_]{1,24}$/'],
            'items.*.sku' => ['nullable', 'string'],
            'items.*.title' => ['present', 'nullable', 'string'],
            'items.*.status' => ['required', 'string', 'max:20'],
            'items.*.url' => ['nullable', 'string'],
            'items.*.modified_at' => ['nullable', 'date'],
            'items.*.fields' => ['present', 'array'],
        ]);
        $siteIds = array_map(fn ($item) => (int) $item['site_id'], $data['items']);
        if (count($siteIds) !== count(array_unique($siteIds))) {
            return $this->error('duplicate_item', 422, 'The same site_id appears twice in this chunk.');
        }
        $encoded = [];
        foreach ($data['items'] as $index => $item) {
            $encoded[$index] = json_encode($item['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            if (strlen($encoded[$index]) > self::MAX_FIELDS_BYTES) {
                return $this->error('item_too_large', 422, "Item {$item['site_id']}: its fields may be at most 512 KB.");
            }
        }

        return DB::transaction(function () use ($export, $number, $hash, $data, $siteIds, $encoded) {
            $export = CatalogExport::query()->lockForUpdate()->find($export->id);
            $chunk = CatalogExportChunk::query()->where('tenant_id', $export->tenant_id)
                ->where('catalog_export_id', $export->id)->where('number', $number)->first();
            if ($chunk) {
                return $chunk->body_sha256 === $hash
                    ? response()->json($this->state($export) + ['chunk' => 'already_received'])
                    : $this->error('chunk_differs', 409, 'This chunk number arrived before with other content.');
            }
            if ($export->status !== 'receiving') {
                return $this->error('export_'.$export->status, 409);
            }
            if ($export->items_received + count($siteIds) > $export->items_expected) {
                return $this->error('too_many_items', 422);
            }
            $taken = CatalogItem::query()->where('tenant_id', $export->tenant_id)
                ->where('catalog_export_id', $export->id)->whereIn('site_id', $siteIds)->pluck('site_id')->all();
            if ($taken) {
                return $this->error('duplicate_item', 422, 'Already received in another chunk: site_id '.implode(', ', $taken).'.');
            }

            foreach ($data['items'] as $index => $item) {
                $row = CatalogItem::create([
                    'tenant_id' => $export->tenant_id,
                    'catalog_export_id' => $export->id,
                    'chunk' => $number,
                    'site_id' => (int) $item['site_id'],
                    'kind' => $item['kind'],
                    // Short columns for lists; the exact text stays in the fields.
                    'sku' => self::clip($item['sku'] ?? null, 100),
                    'title' => self::clip($item['title'] ?? null, 255) ?? '',
                    'status' => $item['status'],
                    'url' => self::clip($item['url'] ?? null, 500),
                    'site_modified_at' => isset($item['modified_at']) ? Carbon::parse($item['modified_at'])->utc() : null,
                    'fields_sha256' => hash('sha256', $encoded[$index]),
                ]);
                CatalogItemBody::create(['catalog_item_id' => $row->id, 'tenant_id' => $export->tenant_id, 'fields' => $item['fields']]);
            }
            CatalogExportChunk::create(['tenant_id' => $export->tenant_id, 'catalog_export_id' => $export->id, 'number' => $number,
                'items' => count($siteIds), 'body_sha256' => $hash, 'received_at' => now()]);
            $export->forceFill([
                'chunks_received' => $export->chunks_received + 1,
                'items_received' => $export->items_received + count($siteIds),
                'last_chunk_at' => now(),
            ])->save();

            return response()->json($this->state($export) + ['chunk' => 'received']);
        });
    }

    public function finish(Request $request, string $key): JsonResponse
    {
        $connector = $this->connector($request);
        $export = $this->find($connector, $key);
        if (! $export) {
            return $this->error('unknown_export', 404);
        }

        return DB::transaction(function () use ($export) {
            $export = CatalogExport::query()->lockForUpdate()->find($export->id);
            if ($export->status === 'complete') {
                return response()->json($this->state($export));
            }
            if ($export->status !== 'receiving') {
                return $this->error('export_'.$export->status, 409);
            }
            if ($missing = $export->missingChunks()) {
                return response()->json(['error' => 'missing_chunks', 'missing' => $missing], 422);
            }
            if ($export->items_received !== $export->items_expected) {
                return $this->error('item_count', 422, "{$export->items_received} items arrived, {$export->items_expected} were announced.");
            }

            $export->forceFill(['status' => 'complete', 'completed_at' => now()])->save();
            ActivityEntry::record('catalog.export_received', $export->tenant, $export, after: [
                'family' => $export->family_name, 'items' => $export->items_received, 'site_user' => $export->site_user,
            ], kind: 'connector');
            // The family now reads this export; its defect report is made by the queue.
            $family = CatalogFamily::completed($export);
            CheckFamily::dispatch($family->id)->afterCommit();
            // Then its sources are listed and the outside ones fetched (docs/CATALOG.md).
            FindSources::dispatch($family->id)->afterCommit();

            return response()->json($this->state($export));
        });
    }

    /** Mark an export failed and log it (also used by the hourly clean-up). */
    public static function fail(CatalogExport $export, string $reason, string $kind = 'system'): void
    {
        $export->forceFill(['status' => 'failed', 'failed_reason' => $reason])->save();
        ActivityEntry::record('catalog.export_failed', $export->tenant, $export, after: [
            'family' => $export->family_name, 'reason' => $reason,
        ], kind: $kind);
    }

    private function connector(Request $request): SiteConnector
    {
        return $request->attributes->get(SiteConnector::class);
    }

    private function find(SiteConnector $connector, string $key): ?CatalogExport
    {
        return CatalogExport::query()->where('tenant_id', $connector->tenant_id)->where('export_key', $key)->first();
    }

    private function state(CatalogExport $export): array
    {
        return [
            'export_key' => $export->export_key,
            'status' => $export->status,
            'chunks_expected' => $export->chunks_expected,
            'chunks_received' => $export->chunks_received,
            'items_expected' => $export->items_expected,
            'items_received' => $export->items_received,
        ];
    }

    private function validated(array $input, array $rules): array
    {
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            throw new ValidationException($validator, response()->json(['error' => 'invalid', 'fields' => $validator->errors()->toArray()], 422));
        }

        return $validator->validated();
    }

    private function error(string $code, int $status, ?string $detail = null): JsonResponse
    {
        return response()->json(array_filter(['error' => $code, 'detail' => $detail]), $status);
    }

    private static function clip(?string $value, int $length): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === null || $value === '' ? null : mb_substr($value, 0, $length);
    }
}
