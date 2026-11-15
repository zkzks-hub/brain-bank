<?php

namespace App\Jobs;

use App\Catalog\Sources;
use App\Models\CatalogFamily;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** List the sources of a family's current export and queue the outside fetches (docs/CATALOG.md). */
class FindSources implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 40;

    public function __construct(public int $familyId) {}

    public function handle(): void
    {
        if ($family = CatalogFamily::query()->with('currentExport')->find($this->familyId)) {
            Sources::find($family);
        }
    }

    public function failed(?Throwable $e): void
    {
        CatalogFamily::query()->whereKey($this->familyId)->update([
            'sources_status' => 'failed',
            'sources_error' => mb_substr($e ? class_basename($e).': '.$e->getMessage() : 'Finding the sources stopped.', 0, 255),
        ]);
    }
}
