<?php

namespace App\Rewards;

use App\Models\ActivityEntry;
use App\Models\CatalogFamily;
use App\Models\Fact;
use App\Models\PointsLine;
use App\Models\PointsRule;
use App\Models\PublishItem;
use App\Models\ReviewSession;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserBadge;
use App\Publishing\PublicCopy;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Badges (S10 part 2, system plan 15; docs/REWARDS.md "Badges"): milestones
 * that mean something, earned from results that still stand.
 *
 * - Checked from the activity log entry of the result (fromEntry, called when
 *   the entry is created, after the points), in the same transaction. A
 *   problem here is reported and never stops the work.
 * - Conflict solver, Gap hunter and Helper count the person's points lines of
 *   their rule that nobody took back, so an undone decision, a fact found
 *   wrong later and points a manager took back do not count. First session,
 *   Family complete and Published count the review and publishing tables.
 * - Earned once per person and company (a unique row), kept once earned, and
 *   only by people who earn points: never the Super Admin, nothing on the
 *   company's behalf. Earning one is logged (rewards.badge_earned) and the
 *   person is told on the bell (kind "badge").
 * - The thresholds and the ranking switch are each company's settings, rows
 *   of points_rules (badge_*, ranking); the defaults are here.
 */
final class Badges
{
    /**
     * The badges: [name, how it is earned, default threshold (null: none), the points rule it counts (null: its own count)].
     * ":n" is the company's threshold.
     */
    public const BADGES = [
        'first_session' => ['First session', 'Finish a first review session with at least one card decided.', null, null],
        'family_complete' => ['Family complete', 'Every fact of a product family is checked, and at least :n of them carry your name (a quarter of them in a smaller family).', 10, null],
        'conflict_solver' => ['Conflict solver', 'Settle :n spec conflicts.', 25, 'conflict'],
        'gap_hunter' => ['Gap hunter', 'Ask :n test questions that find a gap or an error.', 10, 'test'],
        'helper' => ['Helper', 'Answer :n forwarded or open-board questions.', 20, 'answered'],
        'published' => ['Published :n', ':n facts that carry your name are public.', 100, null],
    ];

    /** The highest threshold a company may set. */
    public const THRESHOLD_MAX = 1000;

    /** The switch that shows everyone in the company a ranking of people (off by default, plan 15). */
    public const RANKING = 'ranking';

    /** Families looked at when a bulk approval may have finished some. */
    public const FAMILIES = 200;

    /** Fact ids sent to the public database at once. */
    private const CHUNK = 500;

    // ------------------------------------------------------------------ settings

    /** @return array<string, int> every badge with a threshold: the company's own value or the default */
    public static function thresholds(Tenant $company): array
    {
        $own = self::own($company);
        $out = [];
        foreach (self::BADGES as $key => $badge) {
            if ($badge[2] !== null) {
                $out[$key] = isset($own['badge_'.$key]) ? max(1, (int) $own['badge_'.$key]) : $badge[2];
            }
        }

        return $out;
    }

    /** The ranking of people is shown to everyone in the company. */
    public static function ranking(Tenant $company): bool
    {
        return (int) (self::own($company)[self::RANKING] ?? 0) === 1;
    }

    /** The badge's name, with the company's threshold (Published 100). */
    public static function name(string $key, ?array $thresholds = null): string
    {
        $badge = self::BADGES[$key] ?? null;

        return $badge ? str_replace(':n', (string) ($thresholds[$key] ?? $badge[2] ?? ''), $badge[0]) : $key;
    }

    /** How the badge is earned, with the company's threshold. */
    public static function about(string $key, ?array $thresholds = null): string
    {
        $badge = self::BADGES[$key];

        return str_replace(':n', number_format((int) ($thresholds[$key] ?? $badge[2] ?? 0)), $badge[1]);
    }

    /**
     * Save the thresholds (whole numbers from 1 to THRESHOLD_MAX) and the
     * ranking switch. Logs what changed; nothing when nothing changed.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function saveSettings(Tenant $company, User $actor, array $input): int
    {
        $new = [];
        foreach (self::BADGES as $key => $badge) {
            if ($badge[2] === null) {
                continue;
            }
            $raw = $input[$key] ?? null;
            if (! is_scalar($raw) || ! preg_match('/^\d{1,4}$/', trim((string) $raw)) || (int) $raw < 1 || (int) $raw > self::THRESHOLD_MAX) {
                throw ValidationException::withMessages([$key => 'Give '.self::name($key, [$key => 'N']).' a whole number from 1 to '.number_format(self::THRESHOLD_MAX).'.']);
            }
            $new[$key] = (int) trim((string) $raw);
        }
        $ranking = filter_var($input[self::RANKING] ?? false, FILTER_VALIDATE_BOOLEAN);

        return DB::transaction(function () use ($company, $actor, $new, $ranking) {
            $old = self::thresholds($company);
            $changed = array_keys(array_filter($new, fn (int $v, string $k) => $old[$k] !== $v, ARRAY_FILTER_USE_BOTH));
            $before = array_intersect_key($old, array_flip($changed));
            $after = array_intersect_key($new, array_flip($changed));
            $wasRanking = self::ranking($company);
            if ($wasRanking !== $ranking) {
                $before[self::RANKING] = $wasRanking;
                $after[self::RANKING] = $ranking;
            }
            if ($after === []) {
                return 0;
            }
            $now = now();
            foreach ($after as $key => $value) {
                PointsRule::query()->updateOrCreate(['tenant_id' => $company->id, 'rule' => $key === self::RANKING ? $key : 'badge_'.$key],
                    ['value' => (int) $value, 'updated_by' => $actor->id, 'updated_at' => $now]);
            }
            ActivityEntry::record('rewards.badges_updated', $company, $company, before: $before, after: $after, actor: $actor);

            return count($after);
        });
    }

    // ------------------------------------------------------------------ reading

    /**
     * One person's badges in the company: each badge, earned or not, with its
     * progress where it has a count, and the next one within reach.
     *
     * @return array{badges: list<array{key: string, name: string, about: string, earned: ?\Carbon\CarbonInterface, have: ?int, need: ?int}>, next: ?string, earned: int}
     */
    public static function forPerson(User $user, Tenant $company): array
    {
        $thresholds = self::thresholds($company);
        $earned = UserBadge::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->pluck('earned_at', 'badge');
        $rules = array_values(array_filter(array_column(self::BADGES, 3)));
        $standing = Points::standing($company->id, [$user->id], $rules)[$user->id] ?? [];

        $badges = [];
        foreach (self::BADGES as $key => $badge) {
            $at = $earned[$key] ?? null;
            [$have, $need] = match (true) {
                $badge[3] !== null => [$standing[$badge[3]] ?? 0, $thresholds[$key]],
                $key === 'first_session' => [self::sessions($company->id, $user->id) > 0 ? 1 : 0, 1],
                // Counting the public copy reaches the public database: only while the badge is not earned yet.
                $key === 'published' && $at === null => [self::published($company->id, $user->id, $thresholds[$key]), $thresholds[$key]],
                default => [null, null],
            };
            $badges[] = ['key' => $key, 'name' => self::name($key, $thresholds), 'about' => self::about($key, $thresholds),
                'earned' => $at ? \Carbon\CarbonImmutable::parse($at) : null, 'have' => $have, 'need' => $need];
        }
        // The next badge within reach: the one not earned yet that is closest to done (plan 6.1).
        $next = collect($badges)->filter(fn (array $b) => $b['earned'] === null && $b['need'] && $b['have'] !== null)
            ->sortByDesc(fn (array $b) => [min(1, $b['have'] / $b['need']), -$b['need']])->first();

        return ['badges' => $badges, 'next' => $next['key'] ?? null, 'earned' => $earned->count()];
    }

    /**
     * Badges earned in the company, per person.
     *
     * @param  list<int>  $userIds
     * @return array<int, list<string>> user id => badge keys
     */
    public static function earnedBy(Tenant $company, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $out = [];
        foreach (UserBadge::query()->where('tenant_id', $company->id)->whereIn('user_id', $userIds)->orderBy('earned_at')->orderBy('id')
            ->get(['user_id', 'badge']) as $row) {
            $out[(int) $row->user_id][] = (string) $row->badge;
        }

        return $out;
    }

    // ------------------------------------------------------------------ earning, from the activity log

    /** Check the badges an activity log entry may complete. Called for every new entry (ActivityEntry::created). */
    public static function fromEntry(ActivityEntry $entry): void
    {
        if (! $entry->tenant_id || ! preg_match('/^(knowledge\.(fact|card|added|facts_bulk)_|task\.done$|review\.(test_rated|session_ended)$|publish\.batch_published$)/', (string) $entry->action)) {
            return;
        }
        try {
            self::check($entry);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function check(ActivityEntry $entry): void
    {
        $company = Tenant::query()->find($entry->tenant_id);
        if (! $company) {
            return;
        }
        $action = (string) $entry->action;
        $thresholds = null;
        $limits = function () use (&$thresholds, $company) {
            return $thresholds ??= self::thresholds($company);
        };

        // The points this entry wrote: the badges that count those rules.
        $byRule = array_filter(array_map(fn (array $b) => $b[3], self::BADGES));
        $lines = PointsLine::query()->where('tenant_id', $company->id)->where('activity_id', $entry->id)->whereNull('reverses_id')
            ->where('points', '>', 0)->whereIn('rule', array_values($byRule))->get(['user_id', 'rule']);
        if ($lines->isNotEmpty()) {
            $standing = Points::standing($company->id, $lines->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all(), array_values($byRule));
            foreach ($lines as $line) {
                foreach (array_keys($byRule, $line->rule, true) as $key) {
                    if (($standing[(int) $line->user_id][$line->rule] ?? 0) >= $limits()[$key]) {
                        self::award($company, (int) $line->user_id, $key);
                    }
                }
            }
        }

        switch (true) {
            case $action === 'review.session_ended':
                $session = $entry->subject_type === 'review_session'
                    ? ReviewSession::query()->where('tenant_id', $company->id)->find($entry->subject_id) : null;
                if ($session && $session->decided > 0 && ! $session->on_behalf) {
                    self::award($company, (int) $session->user_id, 'first_session');
                }
                break;

            case in_array($action, ['knowledge.fact_approved', 'knowledge.fact_corrected', 'knowledge.fact_rejected'], true):
                // A rejection can be the decision that leaves nothing waiting in the family.
                $fact = $entry->subject_type === 'fact' ? Fact::query()->where('tenant_id', $company->id)->find($entry->subject_id, ['id', 'site_id']) : null;
                if ($fact) {
                    self::families($company, $limits()['family_complete'], [(int) $fact->site_id]);
                }
                break;

            case $action === 'knowledge.facts_bulk_approved':
                self::families($company, $limits()['family_complete'], null);
                break;

            case $action === 'publish.batch_published':
                if ($entry->subject_type === 'publish_batch') {
                    self::publishedBatch($company, (int) $entry->subject_id, $limits()['published']);
                }
                break;
        }
    }

    /**
     * Families of the products ($siteIds; null: every family) in which every
     * fact is checked: each person whose name is on enough of them earns
     * Family complete.
     *
     * @param  ?list<int>  $siteIds
     */
    private static function families(Tenant $company, int $threshold, ?array $siteIds): void
    {
        $tenant = $company->id;
        $families = CatalogFamily::query()->where('tenant_id', $tenant)->whereNotNull('current_export_id')
            ->when($siteIds !== null, fn ($q) => $q->whereIn('current_export_id', DB::table('catalog_items')->where('tenant_id', $tenant)
                ->whereIn('site_id', $siteIds)->select('catalog_export_id')))
            ->orderBy('id')->limit(self::FAMILIES)->pluck('current_export_id')->map(fn ($id) => (int) $id)->unique();

        foreach ($families as $export) {
            $facts = fn () => Fact::query()->where('facts.tenant_id', $tenant)->where('facts.status', '!=', 'rejected')
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('catalog_items as ci')->whereColumn('ci.site_id', 'facts.site_id')
                    ->where('ci.tenant_id', $tenant)->where('ci.catalog_export_id', $export));
            if ($facts()->whereNotIn('facts.status', Fact::SETTLED)->exists()) {
                continue; // something still waits: the common case, and one cheap query
            }
            $by = $facts()->whereNotNull('facts.reviewed_by')->toBase()->selectRaw('facts.reviewed_by as user_id, count(*) as n')
                ->groupBy('facts.reviewed_by')->pluck('n', 'user_id');
            $total = (int) $by->sum();
            if ($total === 0) {
                continue;
            }
            $need = min($threshold, max(1, (int) ceil($total / 4)));
            foreach ($by as $userId => $n) {
                if ((int) $n >= $need) {
                    self::award($company, (int) $userId, 'family_complete');
                }
            }
        }
    }

    /** After a batch is published: the people whose facts it published, once enough of theirs are public. */
    private static function publishedBatch(Tenant $company, int $batchId, int $threshold): void
    {
        $people = Fact::query()->where('tenant_id', $company->id)->whereNotNull('reviewed_by')
            ->whereIn('id', PublishItem::query()->where('tenant_id', $company->id)->where('publish_batch_id', $batchId)
                ->whereIn('action', ['add', 'change'])->where('outcome', 'published')->select('fact_id'))
            ->distinct()->pluck('reviewed_by')->map(fn ($id) => (int) $id)->all();
        $have = UserBadge::query()->where('tenant_id', $company->id)->where('badge', 'published')->whereIn('user_id', $people)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        foreach (array_diff($people, $have) as $userId) {
            if (Points::eligible($userId, $company->id) && self::published($company->id, $userId, $threshold) >= $threshold) {
                self::award($company, $userId, 'published');
            }
        }
    }

    /**
     * Facts that carry the person's name (checked by them) and are in the
     * public copy now, counted up to $enough. Null when the public database
     * cannot be reached.
     */
    public static function published(int $tenant, int $userId, int $enough): ?int
    {
        $ids = Fact::query()->where('tenant_id', $tenant)->where('reviewed_by', $userId)->whereIn('status', Fact::SETTLED)
            ->where('visibility', 'public')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return 0;
        }

        return rescue(function () use ($tenant, $ids, $enough) {
            $count = 0;
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $count += PublicCopy::db()->table('public_facts')->where('tenant_id', $tenant)->whereIn('fact_id', $chunk)->count();
                if ($count >= $enough) {
                    break;
                }
            }

            return $count;
        }, null);
    }

    /** Review sessions the person finished with a card decided, not on the company's behalf. */
    private static function sessions(int $tenant, int $userId): int
    {
        return ReviewSession::query()->where('tenant_id', $tenant)->where('user_id', $userId)->where('decided', '>', 0)
            ->where('on_behalf', false)->where('status', 'ended')->limit(1)->count();
    }

    /** Give the badge once: the unique row decides, then the log entry (which tells the person on the bell). */
    private static function award(Tenant $company, int $userId, string $key): void
    {
        $user = Points::eligible($userId, $company->id);
        if (! $user) {
            return;
        }
        $now = now();
        $written = UserBadge::query()->insertOrIgnore(['tenant_id' => $company->id, 'user_id' => $user->id, 'badge' => $key, 'earned_at' => $now]);
        if ($written !== 1) {
            return;
        }
        $thresholds = self::thresholds($company);
        $entry = ActivityEntry::record('rewards.badge_earned', $company, $user,
            after: ['badge' => self::name($key, $thresholds), 'person' => $user->name], kind: 'system');
        UserBadge::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('badge', $key)->update(['activity_id' => $entry->id]);
    }

    /** @return array<string, int> the company's own rows of points_rules for badges and the ranking switch */
    private static function own(Tenant $company): array
    {
        return PointsRule::query()->where('tenant_id', $company->id)
            ->where(fn ($q) => $q->where('rule', 'like', 'badge\_%')->orWhere('rule', self::RANKING))
            ->pluck('value', 'rule')->map(fn ($v) => (int) $v)->all();
    }

    /** @return Collection<string, string> badge key => name, for a list of keys */
    public static function names(array $keys, ?array $thresholds = null): Collection
    {
        return collect($keys)->mapWithKeys(fn (string $k) => [$k => self::name($k, $thresholds)]);
    }
}
