<?php

namespace App\Http\Controllers\Connector;

use App\Http\Controllers\Controller;
use App\Models\SiteBatch;
use App\Models\SiteConnector;
use App\Publishing\SiteSync;
use App\Publishing\SyncRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The client site pulls its change batches (system plan 12, docs/CONNECTOR.md
 * "Change batches", docs/SITE-SYNC.md): what waits, one page at a time,
 * then reports the batch applied or undone with the site user's name.
 * Every request has passed VerifyConnectorSignature. Every parameter is in
 * the signed body, never in the query.
 */
class SiteBatchController extends Controller
{
    public const HISTORY = 5;

    /** What waits for the site, what it is working on, and what it can undo. */
    public function index(Request $request): JsonResponse
    {
        $tenant = (int) $this->connector($request)->tenant_id;
        $undoable = SiteSync::undoable($tenant);

        return response()->json([
            'ready' => SiteSync::state(SiteSync::ready($tenant), $undoable),
            'working' => SiteSync::state(SiteSync::working($tenant), $undoable),
            'undoable' => SiteSync::state($undoable, $undoable),
            'recent' => SiteBatch::query()->where('tenant_id', $tenant)->whereIn('status', ['applied', 'undone'])
                ->orderByDesc('number')->limit(self::HISTORY)->get()->map(fn (SiteBatch $b) => SiteSync::state($b, $undoable))->all(),
            'shown' => SiteSync::shown($tenant),
            'page_max' => SiteSync::PAGE,
        ]);
    }

    public function show(Request $request, int $number): JsonResponse
    {
        $tenant = (int) $this->connector($request)->tenant_id;
        $batch = SiteBatch::query()->where('tenant_id', $tenant)->where('number', $number)->first();

        return $batch ? response()->json(SiteSync::state($batch, SiteSync::undoable($tenant))) : $this->error('unknown_batch', 404);
    }

    public function start(Request $request, int $number): JsonResponse
    {
        $data = $this->validated($request->json()->all(), [
            'mode' => ['required', 'string', 'in:'.implode(',', SiteSync::MODES)],
            'site_user' => ['nullable', 'string', 'max:120'],
            'plugin_version' => ['nullable', 'string', 'max:20'],
        ]);

        return $this->answer(function () use ($request, $number, $data) {
            $connector = $this->connector($request);
            $batch = SiteSync::start($connector, $number, $data['mode'], $data['site_user'] ?? null, $data['plugin_version'] ?? null);

            return SiteSync::state($batch, SiteSync::undoable((int) $connector->tenant_id));
        });
    }

    public function items(Request $request, int $number): JsonResponse
    {
        $data = $this->validated($request->json()->all(), [
            'for' => ['required', 'string', 'in:apply,undo,preview'],
            'after' => ['nullable', 'integer', 'min:0'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.SiteSync::PAGE],
        ]);

        return $this->answer(fn () => SiteSync::page($this->connector($request), $number, $data['for'],
            (int) ($data['after'] ?? 0), (int) ($data['limit'] ?? SiteSync::PAGE)));
    }

    public function finish(Request $request, int $number): JsonResponse
    {
        $data = $this->validated($request->json()->all(), [
            'mode' => ['required', 'string', 'in:'.implode(',', SiteSync::MODES)],
            'site_user' => ['nullable', 'string', 'max:120'],
            'missing' => ['nullable', 'array', 'max:'.SiteSync::MAX_PRODUCTS],
            'missing.*' => ['integer', 'min:1'],
        ]);

        return $this->answer(function () use ($request, $number, $data) {
            $connector = $this->connector($request);
            $batch = SiteSync::finish($connector, $number, $data['mode'], $data['site_user'] ?? null, $data['missing'] ?? []);

            return SiteSync::state($batch, SiteSync::undoable((int) $connector->tenant_id));
        });
    }

    private function answer(callable $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (SyncRefused $e) {
            return $this->error($e->error, $e->status, $e->detail);
        }
    }

    private function connector(Request $request): SiteConnector
    {
        return $request->attributes->get(SiteConnector::class);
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
}
