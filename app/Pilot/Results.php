<?php

namespace App\Pilot;

use App\Models\Card;
use App\Models\CatalogItem;
use App\Models\Fact;
use App\Models\Pilot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A pilot's measured results (docs/PILOT.md "Results"), counted live from
 * the review tables; nothing is stored.
 *
 * - Review work: decisions of the pilot's people on the family's cards, from
 *   the start of the first day to the end of the last (or to when it was
 *   ended early). Undone decisions do not count; skips count apart. Minutes
 *   add up the time spent on those cards, skips and undone ones included,
 *   since that time was given.
 * - The family: its facts checked and conflicts settled now, and the cards
 *   still waiting; this is where the family stands, whoever did the work.
 * - Test answers: test questions about the family the pilot's people asked
 *   during the pilot, and how they rated the answers.
 * - AI cost: what reading the family's sources and drafting its answers has
 *   cost so far, before and during the pilot (no target; plan E1).
 *
 * A fixed number of queries whatever the pilot's size.
 */
final class Results
{
    /** Decisions read for the medians and weeks; a pilot of five people for six weeks stays far below it. */
    public const MAX_DECISIONS = 50000;

    /**
     * @return array<string, mixed>
     */
    public static function for(Pilot $pilot, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $state = $pilot->state($now);
        [$from, $to] = $pilot->window();
        $until = $now->lt($to) ? $now : $to;
        $elapsed = $until->gt($from) ? $from->diffInSeconds($until) / 86400 : 0.0;
        $fullWeeks = (int) floor($elapsed / 7 + 1e-9);

        $people = $pilot->people()->orderBy('name')->get(['users.id', 'users.name']);
        $ids = $people->pluck('id')->map(fn ($id) => (int) $id)->all();
        $rows = $state === 'planned' || $ids === [] ? collect() : self::decisions($pilot, $ids, $from, $until);
        $capped = $rows->count() >= self::MAX_DECISIONS;

        $work = self::work($rows, $people, $from, max(1, (int) ceil($elapsed / 7 - 1e-9)));
        $family = self::family($pilot);
        $tests = $state === 'planned' || $ids === [] ? ['asked' => 0, 'rated' => 0, 'right' => 0] : self::tests($pilot, $ids, $from, $until);

        $measures = [
            'minutes_week' => $fullWeeks === 0 ? null : self::lowestWeek($work['people'], $fullWeeks),
            'seconds_card' => $work['totals']['decided'] === 0 ? null : $work['totals']['median'],
            'fast_share' => self::share($work['totals']['fast'], $work['totals']['approved']),
            'accuracy' => self::share($work['totals']['approved'], $work['totals']['approved'] + $work['totals']['corrected'] + $work['totals']['rejected']),
            'coverage' => self::share($family['checked'], $family['facts']),
            'conflicts' => $family['conflicts'] === 0 ? 100.0 : self::share($family['settled'], $family['conflicts']),
            'test_right' => self::share($tests['right'], $tests['rated']),
        ];
        $samples = [
            'minutes_week' => $fullWeeks,
            'seconds_card' => $work['totals']['decided'],
            'fast_share' => $work['totals']['approved'],
            'accuracy' => $work['totals']['approved'] + $work['totals']['corrected'] + $work['totals']['rejected'],
            'coverage' => $family['facts'],
            'conflicts' => $family['conflicts'],
            'test_right' => $tests['rated'],
        ];

        $targets = [];
        foreach (Targets::clean($pilot->targets) as $key => $value) {
            $targets[$key] = [
                'target' => $value,
                'measured' => $measures[$key],
                'sample' => $samples[$key],
                'verdict' => $state === 'planned' ? 'waiting' : self::verdict($key, $measures[$key], $samples[$key], $value, $state),
            ];
        }
        $counts = array_count_values(array_column($targets, 'verdict'));

        return [
            'state' => $state,
            'from' => $from,
            'to' => $to,
            'until' => $until,
            'day' => $state === 'planned' ? 0 : min($pilot->days(), (int) floor($elapsed) + ($state === 'running' ? 1 : 0)),
            'full_weeks' => $fullWeeks,
            'people' => $work['people'],
            'weeks' => $work['weeks'],
            'totals' => $work['totals'],
            'family' => $family,
            'tests' => $tests,
            'targets' => $targets,
            'summary' => ['met' => $counts['met'] ?? 0, 'missed' => $counts['missed'] ?? 0, 'total' => count($targets)],
            'capped' => $capped,
        ];
    }

    /**
     * The pilot's people's decisions on the family's cards in the window.
     *
     * @param  list<int>  $ids
     * @return Collection<int, object{user_id: int, action: string, seconds: int, fast: int, review_session_id: int, created_at: string, undone_at: ?string}>
     */
    private static function decisions(Pilot $pilot, array $ids, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return DB::table('reviews')
            ->join('cards', fn ($join) => $join->on('cards.id', '=', 'reviews.card_id')->on('cards.tenant_id', '=', 'reviews.tenant_id'))
            ->where('reviews.tenant_id', $pilot->tenant_id)->where('cards.catalog_family_id', $pilot->catalog_family_id)
            ->whereIn('reviews.user_id', $ids)
            ->where('reviews.created_at', '>=', $from->toDateTimeString())->where('reviews.created_at', '<', $until->toDateTimeString())
            ->orderBy('reviews.id')->limit(self::MAX_DECISIONS)
            ->get(['reviews.user_id', 'reviews.action', 'reviews.seconds', 'reviews.fast', 'reviews.review_session_id', 'reviews.created_at', 'reviews.undone_at']);
    }

    /**
     * Per person, per pilot week, and in all.
     *
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, User>  $people
     * @return array{people: list<array<string, mixed>>, weeks: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    private static function work(Collection $rows, Collection $people, CarbonImmutable $from, int $weeks): array
    {
        $blank = fn () => ['sessions' => [], 'seconds' => 0, 'decided' => 0, 'times' => [], 'approved' => 0, 'fast' => 0,
            'corrected' => 0, 'rejected' => 0, 'internal' => 0, 'forwarded' => 0, 'skipped' => 0, 'weeks' => array_fill(1, $weeks, 0)];
        $by = [];
        foreach ($people as $person) {
            $by[(int) $person->id] = $blank();
        }
        $all = $blank();
        $weekRows = array_fill(1, $weeks, ['seconds' => 0, 'decided' => 0, 'people' => []]);

        foreach ($rows as $row) {
            $user = (int) $row->user_id;
            if (! isset($by[$user])) {
                continue;
            }
            $seconds = (int) $row->seconds;
            $week = min($weeks, max(1, intdiv(max(0, CarbonImmutable::parse($row->created_at, 'UTC')->getTimestamp() - $from->getTimestamp()), 7 * 86400) + 1));
            foreach ([&$by[$user], &$all] as &$bucket) {
                $bucket['seconds'] += $seconds;
                $bucket['weeks'][$week] += $seconds;
                $bucket['sessions'][(int) $row->review_session_id] = true;
            }
            unset($bucket);
            $weekRows[$week]['seconds'] += $seconds;
            $weekRows[$week]['people'][$user] = true;
            if ($row->undone_at !== null) {
                continue;
            }
            $key = match ($row->action) {
                'approve' => 'approved', 'correct' => 'corrected', 'reject' => 'rejected', 'internal' => 'internal',
                'forward' => 'forwarded', 'skip' => 'skipped', default => null,
            };
            if ($key === null) {
                continue;
            }
            foreach ([&$by[$user], &$all] as &$bucket) {
                $bucket[$key]++;
                if ($key !== 'skipped') {
                    $bucket['decided']++;
                    $bucket['times'][] = $seconds;
                }
                if ($key === 'approved' && $row->fast) {
                    $bucket['fast']++;
                }
            }
            unset($bucket);
            if ($key !== 'skipped') {
                $weekRows[$week]['decided']++;
            }
        }

        $shape = fn (array $b) => [
            'sessions' => count($b['sessions']),
            'minutes' => (int) round($b['seconds'] / 60),
            'decided' => $b['decided'],
            'median' => self::median($b['times']),
            'approved' => $b['approved'],
            'fast' => $b['fast'],
            'corrected' => $b['corrected'],
            'rejected' => $b['rejected'],
            'internal' => $b['internal'],
            'forwarded' => $b['forwarded'],
            'skipped' => $b['skipped'],
            'week_minutes' => array_map(fn (int $s) => (int) round($s / 60), $b['weeks']),
        ];

        return [
            'people' => $people->map(fn (User $p) => ['user' => (int) $p->id, 'name' => (string) $p->name] + $shape($by[(int) $p->id]))->values()->all(),
            'weeks' => collect($weekRows)->map(fn (array $w, int $n) => ['week' => $n, 'minutes' => (int) round($w['seconds'] / 60),
                'decided' => $w['decided'], 'people' => count($w['people'])])->values()->all(),
            'totals' => $shape($all),
        ];
    }

    /**
     * The fewest minutes any person gave in a full week, and whose week it was.
     *
     * @param  list<array<string, mixed>>  $people
     */
    private static function lowestWeek(array $people, int $fullWeeks): ?float
    {
        $lowest = null;
        foreach ($people as $person) {
            for ($week = 1; $week <= $fullWeeks; $week++) {
                $minutes = (int) ($person['week_minutes'][$week] ?? 0);
                $lowest = $lowest === null ? $minutes : min($lowest, $minutes);
            }
        }

        return $lowest === null ? null : (float) $lowest;
    }

    /**
     * The family now: its facts (as the CEO overview counts them), conflicts
     * settled, cards waiting, and what its pipeline has cost.
     *
     * @return array{products: int, facts: int, checked: int, conflicts: int, settled: int, waiting: int, cost: float, has_export: bool}
     */
    public static function family(Pilot $pilot): array
    {
        $tenant = $pilot->tenant_id;
        $export = $pilot->family?->current_export_id;
        $empty = ['products' => 0, 'facts' => 0, 'checked' => 0, 'conflicts' => 0, 'settled' => 0, 'has_export' => $export !== null];
        $waiting = Card::query()->where('tenant_id', $tenant)->where('catalog_family_id', $pilot->catalog_family_id)->waiting()->count();
        $drafts = (float) DB::table('drafts')->where('tenant_id', $tenant)->where('catalog_family_id', $pilot->catalog_family_id)->sum('cost');
        if ($export === null) {
            return $empty + ['waiting' => $waiting, 'cost' => round($drafts, 4)];
        }

        $sites = CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $export)->select('site_id');
        $facts = Fact::query()->where('tenant_id', $tenant)->whereIn('site_id', $sites)->toBase()->selectRaw("
            sum(case when status != 'rejected' then 1 else 0 end) as n,
            sum(case when status in ('approved', 'corrected') then 1 else 0 end) as checked,
            sum(case when agreement = 'conflict' then 1 else 0 end) as conflicts,
            sum(case when agreement = 'conflict' and status in ('approved', 'corrected', 'rejected') then 1 else 0 end) as settled")->first();
        $extractions = (float) DB::table('extractions')->where('tenant_id', $tenant)->whereIn('site_id', (clone $sites)->toBase())->sum('cost');

        return [
            'products' => (int) CatalogItem::query()->where('tenant_id', $tenant)->where('catalog_export_id', $export)->count(),
            'facts' => (int) ($facts->n ?? 0),
            'checked' => (int) ($facts->checked ?? 0),
            'conflicts' => (int) ($facts->conflicts ?? 0),
            'settled' => (int) ($facts->settled ?? 0),
            'waiting' => $waiting,
            'cost' => round($extractions + $drafts, 4),
            'has_export' => true,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array{asked: int, rated: int, right: int}
     */
    private static function tests(Pilot $pilot, array $ids, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $row = DB::table('test_cases')->where('tenant_id', $pilot->tenant_id)->where('catalog_family_id', $pilot->catalog_family_id)
            ->whereIn('asked_by', $ids)->whereNull('removed_at')
            ->where('created_at', '>=', $from->toDateTimeString())->where('created_at', '<', $until->toDateTimeString())
            ->selectRaw("count(*) as asked, sum(case when rating is not null then 1 else 0 end) as rated, sum(case when rating = 'right' then 1 else 0 end) as right_ones")
            ->first();

        return ['asked' => (int) ($row->asked ?? 0), 'rated' => (int) ($row->rated ?? 0), 'right' => (int) ($row->right_ones ?? 0)];
    }

    private static function verdict(string $key, ?float $measured, int $sample, int $target, string $state): string
    {
        $few = match ($key) {
            'minutes_week' => $sample === 0 ? ($state === 'ended' ? 'few' : 'waiting') : null,
            'seconds_card', 'fast_share', 'accuracy' => $sample < Targets::FEW_DECISIONS ? 'few' : null,
            'test_right' => $sample < Targets::FEW_RATED ? 'few' : null,
            'coverage' => $sample === 0 ? 'few' : null,
            default => null,
        };
        if ($few !== null || $measured === null) {
            return $few ?? 'few';
        }
        if (Targets::reached($key, $measured, $target)) {
            return 'met';
        }

        // A full week below the minutes cannot be made up; the rest can still move while the pilot runs.
        return $state === 'ended' || $key === 'minutes_week' ? 'missed' : 'open';
    }

    /** @param  list<int>  $values */
    private static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 ? $values[$mid] : (int) round(($values[$mid - 1] + $values[$mid]) / 2);
    }

    private static function share(int $part, int $whole): ?float
    {
        return $whole === 0 ? null : round($part * 100 / $whole, 1);
    }
}
