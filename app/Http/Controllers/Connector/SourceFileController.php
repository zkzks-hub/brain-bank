<?php

namespace App\Http\Controllers\Connector;

use App\Catalog\Sources;
use App\Http\Controllers\Controller;
use App\Models\CatalogExport;
use App\Models\CatalogItem;
use App\Models\CatalogItemBody;
use App\Models\CatalogSource;
use App\Models\SiteConnector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The site sends its own sources (product page as shown, datasheets in its
 * uploads) after an export is complete, because Brain Bank never calls the
 * site (docs/CONNECTOR.md "Source files"). Only addresses the export itself
 * names for that product are taken.
 */
class SourceFileController extends Controller
{
    /** Largest file, before base64 (the signed body stays under 8 MB). */
    public const MAX_FILE_BYTES = 6 * 1024 * 1024;

    /** Which of these files Brain Bank still needs: "send", "have" (same sha256 stored) or "refused". */
    public function check(Request $request, string $key): JsonResponse
    {
        if (! ($export = $this->export($request, $key)) instanceof CatalogExport) {
            return $export;
        }
        $data = $this->valid($request->all(), [
            'files' => ['required', 'array', 'min:1', 'max:50'],
            'files.*.site_id' => ['required', 'integer', 'min:1'],
            'files.*.kind' => ['required', 'in:page,datasheet'],
            'files.*.url' => ['required', 'string', 'max:1000'],
            'files.*.sha256' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }

        $answers = [];
        foreach ($data['files'] as $file) {
            $url = Sources::cleanUrl($file['url']);
            $answer = 'refused';
            if ($url && $this->named($export, (int) $file['site_id'], $file['kind'], $url)) {
                $source = $this->source($export, (int) $file['site_id'], $url);
                $answer = $source?->latestSnapshot?->sha256 === $file['sha256'] ? 'have' : 'send';
                if ($answer === 'have') {
                    $source->forceFill(['status' => 'stored', 'checked_at' => now()])->save();
                }
            }
            $answers[] = ['site_id' => (int) $file['site_id'], 'url' => $file['url'], 'answer' => $answer];
        }

        return response()->json(['files' => $answers]);
    }

    /** One file, base64 in the signed JSON body. */
    public function store(Request $request, string $key): JsonResponse
    {
        if (! ($export = $this->export($request, $key)) instanceof CatalogExport) {
            return $export;
        }
        $data = $this->valid($request->all(), [
            'site_id' => ['required', 'integer', 'min:1'],
            'kind' => ['required', 'in:page,datasheet'],
            'url' => ['required', 'string', 'max:1000'],
            'content' => ['required', 'string'],
        ]);
        if ($data instanceof JsonResponse) {
            return $data;
        }
        $url = Sources::cleanUrl($data['url']);
        if (! $url || ! $this->named($export, (int) $data['site_id'], $data['kind'], $url)) {
            return $this->error('not_in_export', 422, 'This export does not name that address for that product.');
        }
        $bytes = base64_decode($data['content'], true);
        if ($bytes === false || $bytes === '') {
            return $this->error('invalid', 422, 'content is not base64.');
        }
        if (strlen($bytes) > self::MAX_FILE_BYTES) {
            return $this->error('file_too_large', 413, 'Files up to 6 MB are taken.');
        }
        if ($data['kind'] === 'datasheet' && ! str_starts_with($bytes, '%PDF-')) {
            return $this->error('not_a_pdf', 422);
        }
        if ($data['kind'] === 'page' && ! preg_match('/<(?:!doctype\s+html|html)[\s>]/i', substr($bytes, 0, 4096))) {
            return $this->error('not_a_page', 422);
        }

        $source = $this->source($export, (int) $data['site_id'], $url) ?? CatalogSource::query()->create([
            'tenant_id' => $export->tenant_id, 'site_id' => (int) $data['site_id'], 'kind' => $data['kind'], 'origin' => 'site',
            'url' => $url, 'url_hash' => hash('sha256', $url), 'host' => Sources::host($url), 'status' => 'waiting',
        ]);
        $before = $source->latest_snapshot_id;
        $snapshot = Sources::store($source, $bytes, $data['kind'] === 'datasheet' ? 'application/pdf' : 'text/html', 'site');

        return response()->json(['stored' => $snapshot->id === $before ? 'unchanged' : 'new', 'sha256' => $snapshot->sha256]);
    }

    /** The export, complete and of this company; or the refusal. */
    private function export(Request $request, string $key): CatalogExport|JsonResponse
    {
        $connector = $request->attributes->get(SiteConnector::class);
        $export = CatalogExport::query()->where('tenant_id', $connector->tenant_id)->where('export_key', $key)->first();
        if (! $export) {
            return $this->error('unknown_export', 404);
        }

        return $export->status === 'complete' ? $export : $this->error('export_not_complete', 409);
    }

    /** True when the export lists this address as this product's page or one of its datasheets, on the site itself. */
    private function named(CatalogExport $export, int $siteId, string $kind, string $url): bool
    {
        $item = CatalogItem::query()->where('tenant_id', $export->tenant_id)->where('catalog_export_id', $export->id)->where('site_id', $siteId)->first();
        if (! $item) {
            return false;
        }
        $fields = CatalogItemBody::query()->where('tenant_id', $export->tenant_id)->where('catalog_item_id', $item->id)->value('fields');
        $fields = is_string($fields) ? json_decode($fields, true) : $fields;
        foreach (Sources::candidates($item->status, $item->url, is_array($fields) ? $fields : [], Sources::host((string) $export->site_url)) as $c) {
            if ($c['url'] === $url && $c['kind'] === $kind && $c['origin'] === 'site') {
                return true;
            }
        }

        return false;
    }

    private function source(CatalogExport $export, int $siteId, string $url): ?CatalogSource
    {
        return CatalogSource::query()->where('tenant_id', $export->tenant_id)->where('site_id', $siteId)
            ->where('url_hash', hash('sha256', $url))->with('latestSnapshot')->first();
    }

    private function valid(array $input, array $rules): array|JsonResponse
    {
        $validator = Validator::make($input, $rules);

        return $validator->fails() ? response()->json(['error' => 'invalid', 'fields' => $validator->errors()->toArray()], 422) : $validator->validated();
    }

    private function error(string $code, int $status, ?string $detail = null): JsonResponse
    {
        return response()->json(array_filter(['error' => $code, 'detail' => $detail]), $status);
    }
}
