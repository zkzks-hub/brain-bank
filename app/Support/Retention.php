<?php

namespace App\Support;

use App\Models\ActivityEntry;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Personal data kept only as long as needed (quality review M6, Help
 * "Privacy"): the network address and browser of an activity log entry are
 * blanked once the entry is older than MONTHS; the entry itself stays, so
 * the log still says who did what and when.
 *
 * This is the one change ever made to logged rows. It goes through the query
 * builder on purpose: the model refuses updates (append only).
 *
 * Runs hourly with Cleanup. Entries are walked in id order from a mark kept in
 * the settings (ids grow with time), so each run reads only rows it has not
 * finished, in batches, and stops at the first entry that is still young.
 */
final class Retention
{
    /** Months an entry keeps its address and browser. Help "Privacy" states it; HelpDocsTest checks they agree. */
    public const MONTHS = 12;

    public const MARK = 'retention.activity_log_id';

    private const BATCH = 2000;

    private const MAX_BATCHES = 25;

    /** Blank the address and browser of entries older than MONTHS. Returns how many entries changed. */
    public static function run(): int
    {
        $cutoff = now()->subMonths(self::MONTHS);
        $mark = (int) Setting::get(self::MARK, 0);
        $blanked = 0;

        for ($i = 0; $i < self::MAX_BATCHES; $i++) {
            $rows = ActivityEntry::query()->toBase()->where('id', '>', $mark)->orderBy('id')->limit(self::BATCH)->get(['id', 'created_at']);
            $old = $rows->takeWhile(fn ($row) => Carbon::parse($row->created_at)->lt($cutoff));
            if ($old->isEmpty()) {
                break;
            }

            $last = (int) $old->last()->id;
            $blanked += ActivityEntry::query()->toBase()
                ->where('id', '>', $mark)->where('id', '<=', $last)
                ->where(fn ($q) => $q->whereNotNull('ip_address')->orWhereNotNull('device'))
                ->update(['ip_address' => null, 'device' => null]);
            $mark = $last;
            Setting::put(self::MARK, $mark);

            if ($old->count() < $rows->count()) {
                break; // reached entries that are still young
            }
        }

        return $blanked;
    }
}
