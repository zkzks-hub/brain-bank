<?php

namespace App\Connector;

use App\Http\Controllers\Connector\ExportController;
use App\Models\CatalogExport;
use Illuminate\Support\Facades\DB;

/** Hourly: forget used request ids past the signature window, and fail exports that stalled. */
final class Housekeeping
{
    /** @return array{nonces: int, failed: int} */
    public static function run(): array
    {
        $nonces = DB::table('connector_nonces')->where('seen_at', '<', now()->subSeconds(2 * Signature::WINDOW_SECONDS))->delete();

        $failed = 0;
        CatalogExport::query()->where('status', 'receiving')
            ->where(fn ($q) => $q->where('last_chunk_at', '<', now()->subHours(CatalogExport::STALE_AFTER_HOURS))
                ->orWhere(fn ($q) => $q->whereNull('last_chunk_at')->where('created_at', '<', now()->subHours(CatalogExport::STALE_AFTER_HOURS))))
            ->with('tenant')->orderBy('id')->each(function (CatalogExport $export) use (&$failed) {
                ExportController::fail($export, 'No chunk arrived for '.CatalogExport::STALE_AFTER_HOURS.' hours.');
                $failed++;
            });

        return ['nonces' => $nonces, 'failed' => $failed];
    }
}
