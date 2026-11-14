<?php

namespace App\Jobs;

use App\Catalog\Reconcile;
use App\Models\CatalogFamily;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/** Make the defect report of a family's current export (queued: docs/DATA-AT-SCALE.md rule 7). */
class CheckFamily implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 40;

    public function __construct(public int $familyId) {}

    public function handle(): void
    {
        if ($family = CatalogFamily::query()->find($this->familyId)) {
            Reconcile::run($family);
        }
    }

    public function failed(?Throwable $e): void
    {
        CatalogFamily::query()->whereKey($this->familyId)->update([
            'check_status' => 'failed',
            'check_error' => mb_substr($e ? class_basename($e).': '.$e->getMessage() : 'The check stopped.', 0, 255),
        ]);
    }
}
