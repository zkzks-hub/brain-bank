<?php

namespace App\Knowledge;

use App\Models\CatalogFamily;

/**
 * Where the reading of a family's sources stands (step 4 on the family page;
 * docs/KNOWLEDGE.md "Live progress"), from Extractor::summary(). The page and
 * its live updates (CatalogFamilyController::live) both read it, so they
 * always say the same thing.
 *
 * phase:
 * - none: nothing to read yet (no export, or no stored source);
 * - paused: someone pressed Stop reading (Extractor::pause);
 * - waiting: some readings wait for AI (no model may take the task, or a cap);
 * - reading: readings are queued or under way;
 * - done: every stored source is read;
 * - ended: nothing is queued, but some sources failed or are not read yet.
 * live: the page should keep asking for news (reading, or waiting with work left).
 */
final class ReadingProgress
{
    /** Seconds between two live updates of the page. */
    public const EVERY = 10;

    /** Without scripts the page reloads itself this often while reading runs. */
    public const RELOAD = 30;

    /**
     * @param  array{states: array<string, int>, found: int, verified: int, dropped: int, cost: float, unread: int, sources: int}|null  $summary
     * @return array{phase: string, live: bool, total: int, done: int, left: int, failed: int, waiting: int, unread: int, percent: int, message: string}
     */
    public static function of(CatalogFamily $family, ?array $summary): array
    {
        $states = $summary['states'] ?? [];
        $total = (int) ($summary['sources'] ?? 0);
        $done = ($states['done'] ?? 0) + ($states['skipped'] ?? 0);
        $left = ($states['queued'] ?? 0) + ($states['running'] ?? 0);
        $failed = $states['failed'] ?? 0;
        $waiting = $states['waiting'] ?? 0;
        $unread = (int) ($summary['unread'] ?? 0);

        $phase = match (true) {
            $total === 0 => 'none',
            $family->readingIsPaused() => 'paused',
            $waiting > 0 => 'waiting',
            $left > 0 => 'reading',
            $failed === 0 && $unread === 0 => 'done',
            default => 'ended',
        };
        $read = number_format($done).' of '.number_format($total).' '.($total === 1 ? 'source' : 'sources').' read';

        return [
            'phase' => $phase,
            'live' => $left > 0 && in_array($phase, ['reading', 'waiting'], true),
            'total' => $total, 'done' => $done, 'left' => $left, 'failed' => $failed, 'waiting' => $waiting, 'unread' => $unread,
            'percent' => $total > 0 ? (int) floor(100 * min($done, $total) / $total) : 0,
            'message' => match ($phase) {
                'none' => 'Nothing to read yet.',
                'paused' => "Reading is stopped: {$read}. Nothing is lost.",
                'waiting' => "Reading waits for AI: {$read}.",
                'reading' => "Reading the sources: {$read}.",
                'done' => "Reading finished: {$read}.",
                default => "Reading ended: {$read}".($failed ? ', '.number_format($failed).' failed' : '').($unread ? ', '.number_format($unread).' not read yet' : '').'.',
            },
        ];
    }
}
