<?php

namespace App\Rewards;

use App\Knowledge\WeeklyEmails;
use App\Models\ActivityEntry;
use App\Models\Card;
use App\Models\Fact;
use App\Models\Membership;
use App\Models\PointsLine;
use App\Models\PointsRule;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\TestQuestion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Points (S10 part 1, system plan 15; docs/REWARDS.md): points follow checked
 * results, not clicks.
 *
 * - Written from the activity log entry of the result (fromEntry, called when
 *   the entry is created), in the same transaction: every point is a ledger
 *   row tied to one logged action, and an action that is rolled back earns
 *   nothing.
 * - Never taken away by deleting: a reversal is a row of its own (undone
 *   decision, a fact found wrong later, a removed test question, or a CEO or
 *   the Super Admin taking a line back with a reason). Totals are sums of the
 *   ledger, so they always match it.
 * - Only for active people of the company. The Super Admin, decisions made on
 *   the company's behalf, approvals in under Review::FAST_SECONDS, bulk
 *   approvals, skips and forwards earn nothing. Approval and test question
 *   points stop at their daily limits. Nothing rewards streaks or presence.
 * - The values are each company's settings (points_rules); the defaults are here.
 */
final class Points
{
    /** The rules: [what earns it, default points, who gets it]. */
    public const RULES = [
        'answered' => ['Answered a forwarded or open-board question', 15, 'The person who answers a task: decides the card that was forwarded, given or claimed from the board, or adds the statement that closes an open question.'],
        'correction' => ['Correction accepted', 10, 'The person whose correction becomes the fact\'s value, or replaces a drafted answer or an added statement.'],
        'conflict' => ['Spec conflict resolved', 10, 'The person who settles a fact whose sources disagree (instead of the approval or correction points).'],
        'added' => ['Statement added and approved', 8, 'The person who added the statement, once a reviewer finds it true (kept internal counts too).'],
        'test' => ['Test question that exposed a gap or an error', 5, 'The person who asked it, the first time its answer is rated wrong or incomplete, up to the daily limit.'],
        'approval' => ['Approval', 1, 'The reviewer, up to the daily limit, and none for a decision made in under '.\App\Knowledge\Review::FAST_SECONDS.' seconds.'],
    ];

    /** Limits that are settings too: [label, default, highest, what it does]. */
    public const LIMITS = [
        'approval_daily' => ['Approval points a day, at most', 30, 500, 'Approvals above this, in one day of the person\'s time zone, earn nothing.'],
        'test_daily' => ['Test question points a day, at most', 25, 500, 'The person rates their own test answers, so this keeps a day of questions asked only for points in check.'],
    ];

    /** The rules with a daily limit, and its key. */
    private const DAILY = ['approval' => 'approval_daily', 'test' => 'test_daily'];

    /** The highest value a rule may have. */
    public const RULE_MAX = 100;

    /** Why a line was taken back. */
    public const REASONS = [
        'undone' => 'The decision was undone',
        'found_wrong' => 'The fact was found wrong later',
        'removed' => 'The test question was taken out of the test set',
        'manual' => 'Taken back by a manager',
    ];

    /** Rules for a decision on one fact: a person holds at most one live line of these per fact. */
    private const DECISIONS = ['approval', 'correction', 'conflict'];

    /** Lines on one page of a ledger. */
    public const PAGE = 30;

    public const REASON_MAX = 500;

    // ------------------------------------------------------------------ settings

    /** @return array<string, int> every rule and limit of the company, its own value or the default */
    public static function values(Tenant $company): array
    {
        $own = PointsRule::query()->where('tenant_id', $company->id)->pluck('value', 'rule')->all();
        $values = [];
        foreach (self::RULES + self::LIMITS as $key => $rule) {
            $values[$key] = isset($own[$key]) ? (int) $own[$key] : $rule[1];
        }

        return $values;
    }

    /** CEOs of the company and the Super Admin change the values. */
    public static function canManage(User $user, ?Tenant $company): bool
    {
        return $user->managesPeopleIn($company);
    }

    /**
     * Save new values: whole numbers from 0 to RULE_MAX (limits to their own
     * highest). Logs what changed; nothing when nothing changed.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public static function saveValues(Tenant $company, User $actor, array $input): int
    {
        $new = [];
        foreach (self::RULES + self::LIMITS as $key => $rule) {
            $raw = $input[$key] ?? null;
            $max = self::LIMITS[$key][2] ?? self::RULE_MAX;
            if (! is_scalar($raw) || ! preg_match('/^\d{1,4}$/', trim((string) $raw)) || (int) $raw > $max) {
                throw ValidationException::withMessages([$key => "Give {$rule[0]} a whole number from 0 to {$max}."]);
            }
            $new[$key] = (int) trim((string) $raw);
        }

        return DB::transaction(function () use ($company, $actor, $new) {
            $old = self::values($company);
            $changed = array_keys(array_filter($new, fn (int $v, string $k) => $old[$k] !== $v, ARRAY_FILTER_USE_BOTH));
            if ($changed === []) {
                return 0;
            }
            $now = now();
            foreach ($changed as $key) {
                PointsRule::query()->updateOrCreate(['tenant_id' => $company->id, 'rule' => $key], ['value' => $new[$key], 'updated_by' => $actor->id, 'updated_at' => $now]);
            }
            ActivityEntry::record('rewards.values_updated', $company, $company,
                before: array_intersect_key($old, array_flip($changed)), after: array_intersect_key($new, array_flip($changed)), actor: $actor);

            return count($changed);
        });
    }

    // ------------------------------------------------------------------ reading

    /**
     * A person's points in the company: this month (in their time zone) and in all.
     *
     * @return array{month: int, total: int}
     */
    public static function totals(User $user, Tenant $company, ?CarbonImmutable $now = null): array
    {
        $from = ($now ?? CarbonImmutable::now())->setTimezone(WeeklyEmails::timezone($user))->startOfMonth()->utc();
        $row = PointsLine::query()->where('tenant_id', $company->id)->where('user_id', $user->id)
            ->selectRaw('coalesce(sum(case when created_at >= ? then points else 0 end), 0) as month, coalesce(sum(points), 0) as total', [$from->toDateTimeString()])
            ->toBase()->first();

        return ['month' => (int) ($row->month ?? 0), 'total' => (int) ($row->total ?? 0)];
    }

    /**
     * Ledger lines, newest first, one page from $before (keyset): one
     * person's, or the company's (managers). Each with what it was for.
     *
     * @return array{lines: Collection<int, PointsLine>, more: ?int}
     */
    public static function lines(Tenant $company, ?User $person = null, ?int $before = null, int $limit = self::PAGE): array
    {
        $lines = PointsLine::query()->where('tenant_id', $company->id)
            ->when($person, fn ($q) => $q->where('user_id', $person->id))
            ->when($before, fn ($q) => $q->where('id', '<', $before))
            ->with(['user:id,name', 'reversal' => fn ($q) => $q->where('tenant_id', $company->id)->select(['id', 'tenant_id', 'reverses_id', 'reason', 'created_at']),
                'reverses' => fn ($q) => $q->where('tenant_id', $company->id)->select(['id', 'tenant_id', 'rule', 'created_at'])])
            ->orderByDesc('id')->limit($limit + 1)->get();
        $more = $lines->count() > $limit ? (int) $lines[$limit - 1]->id : null;
        $lines = $lines->take($limit)->values();
        self::describe($company, $lines);

        return ['lines' => $lines, 'more' => $more];
    }

    /**
     * Results that still stand, per person and rule: award lines nobody took
     * back (badges count these, docs/REWARDS.md "Badges"). One grouped query.
     *
     * @param  list<int>  $userIds
     * @param  list<string>  $rules
     * @return array<int, array<string, int>>
     */
    public static function standing(int $tenant, array $userIds, array $rules): array
    {
        if ($userIds === [] || $rules === []) {
            return [];
        }
        $rows = self::notTakenBack(PointsLine::query()->where('tenant_id', $tenant)->whereIn('user_id', $userIds)
            ->whereIn('rule', $rules)->whereNull('reverses_id')->where('points', '>', 0))
            ->toBase()->selectRaw('user_id, rule, count(*) as n')->groupBy('user_id', 'rule')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->user_id][(string) $row->rule] = (int) $row->n;
        }

        return $out;
    }

    /** One line a manager may take back: an award of the company that is not taken back yet. */
    public static function reversible(Tenant $company, int $id): ?PointsLine
    {
        return self::notTakenBack(PointsLine::query()->where('tenant_id', $company->id)->whereKey($id)->whereNull('reverses_id')
            ->where('points', '>', 0))->first();
    }

    // ------------------------------------------------------------------ a manager takes a line back

    /**
     * A CEO or the Super Admin takes back one line, with a reason. Logged; the
     * person's total drops at once.
     *
     * @throws ValidationException
     */
    public static function takeBack(Tenant $company, User $actor, int $lineId, mixed $reason): PointsLine
    {
        $reason = trim(is_string($reason) ? $reason : '');
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Say why these points are taken back. The person sees it.']);
        }
        if (mb_strlen($reason) > self::REASON_MAX) {
            throw ValidationException::withMessages(['reason' => 'The reason can have at most '.self::REASON_MAX.' characters.']);
        }

        return DB::transaction(function () use ($company, $actor, $lineId, $reason) {
            $line = PointsLine::query()->where('tenant_id', $company->id)->whereKey($lineId)->lockForUpdate()->first();
            if (! $line || $line->reverses_id !== null || $line->points <= 0) {
                abort(404);
            }
            if (PointsLine::query()->where('tenant_id', $company->id)->where('reverses_id', $line->id)->exists()) {
                throw ValidationException::withMessages(['reason' => 'These points were taken back already.']);
            }
            $person = User::query()->find($line->user_id);
            $entry = ActivityEntry::record('rewards.points_taken_back', $company, $person, after: [
                'line' => $line->id, 'rule' => self::RULES[$line->rule][0] ?? $line->rule, 'points' => -$line->points, 'reason' => $reason,
            ], actor: $actor);

            return self::reverseLine($line, $entry, 'manual');
        });
    }

    // ------------------------------------------------------------------ writing, from the activity log

    /**
     * Write the points an activity log entry stands for. Called for every new
     * entry (ActivityEntry::created). A problem here is reported and never
     * stops the work the entry records.
     */
    public static function fromEntry(ActivityEntry $entry): void
    {
        if (! $entry->tenant_id || ! preg_match('/^(knowledge\.(fact|card|added)_|task\.done$|review\.test_(rated|removed)$)/', (string) $entry->action)) {
            return;
        }
        try {
            self::write($entry);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function write(ActivityEntry $entry): void
    {
        $action = (string) $entry->action;
        $after = (array) $entry->after;
        $tenant = (int) $entry->tenant_id;
        $ref = isset($after['session'], $after['card']) ? 'session:'.(int) $after['session'].':card:'.(int) $after['card'] : null;
        $counts = empty($after['on_behalf']);

        switch (true) {
            case (bool) preg_match('/^knowledge\.fact_(approved|corrected|rejected)$/', $action, $m):
                $fact = $entry->subject_type === 'fact' ? Fact::query()->where('tenant_id', $tenant)->find($entry->subject_id) : null;
                if (! $fact) {
                    return;
                }
                $event = $m[1];
                // A fact found wrong: what the earlier decisions on it earned goes. Corrected or rejected,
                // or approved again at the sources' value after someone's correction.
                if ($event !== 'approved' || (((array) $entry->before)['status'] ?? null) === 'corrected') {
                    $live = self::live($tenant)->where('fact_id', $fact->id)->where('points', '>', 0)->get();
                    foreach ($live as $line) {
                        self::reverseLine($line, $entry, 'found_wrong', $ref);
                    }
                }
                if ($event === 'rejected' || ! $counts) {
                    return;
                }
                $rule = $fact->agreement === 'conflict' ? 'conflict' : ($event === 'corrected' ? 'correction' : 'approval');
                $user = self::eligible($entry->user_id, $tenant);
                if (! $user || ($rule === 'approval' && ! empty($after['fast']))) {
                    return;
                }
                if (self::live($tenant)->where('user_id', $user->id)->where('fact_id', $fact->id)->whereIn('rule', self::DECISIONS)->where('points', '>', 0)->exists()) {
                    return; // one decision's points per person and fact: sending it back and approving again earns nothing more
                }
                self::award($entry, $user, $rule, ['fact_id' => $fact->id, 'card_id' => isset($after['card']) ? (int) $after['card'] : null, 'ref' => $ref]);

                return;

            case (bool) preg_match('/^knowledge\.(card|added)_(approved|corrected|internal|rejected)$/', $action, $m):
                // Drafted answers and added statements (no fact): the reviewer, and the person who added it.
                $card = $entry->subject_type === 'card' ? Card::query()->where('tenant_id', $tenant)->find($entry->subject_id) : null;
                if (! $card || ! $counts) {
                    return;
                }
                $outcome = $m[2];
                $reviewer = self::eligible($entry->user_id, $tenant);
                $where = ['card_id' => $card->id, 'ref' => $ref];
                if ($reviewer && $outcome !== 'rejected' && ($outcome === 'corrected' || empty($after['fast']))) {
                    self::award($entry, $reviewer, $outcome === 'corrected' ? 'correction' : 'approval', $where);
                }
                if ($m[1] === 'added' && in_array($outcome, ['approved', 'internal'], true) && $card->added_by && (int) $card->added_by !== (int) $entry->user_id) {
                    $adder = self::eligible((int) $card->added_by, $tenant);
                    if ($adder) {
                        self::award($entry, $adder, 'added', $where);
                    }
                }

                return;

            case $action === 'knowledge.card_decision_undone':
                // Exactly the lines of that decision: its awards, and what it took back from others.
                if ($ref !== null) {
                    foreach (self::live($tenant)->where('ref', $ref)->get() as $line) {
                        self::reverseLine($line, $entry, 'undone');
                    }
                }

                return;

            case $action === 'task.done':
                $task = $entry->subject_type === 'task' ? Task::query()->where('tenant_id', $tenant)->find($entry->subject_id) : null;
                if (! $task || ! in_array($task->end_reason, ['answered', 'gap_closed'], true) || ! $counts || ! empty($after['fast'])) {
                    return;
                }
                $user = self::eligible($task->done_by ? (int) $task->done_by : null, $tenant);
                if (! $user || self::live($tenant)->where('task_id', $task->id)->where('rule', 'answered')->where('points', '>', 0)->exists()) {
                    return;
                }
                $factId = $task->card_id ? Card::query()->where('tenant_id', $tenant)->whereKey($task->card_id)->value('fact_id') : null;
                self::award($entry, $user, 'answered', ['task_id' => $task->id, 'card_id' => $task->card_id ? (int) $task->card_id : null,
                    'fact_id' => $factId ? (int) $factId : null, 'ref' => $ref]);

                return;

            case $action === 'review.test_rated':
                $case = $entry->subject_type === 'testquestion' ? TestQuestion::query()->where('tenant_id', $tenant)->find($entry->subject_id) : null;
                if (! $case || ! in_array($case->rating, TestQuestion::NOT_RIGHT, true)) {
                    return;
                }
                $user = self::eligible($entry->user_id, $tenant);
                // Once per test question, ever: rating it again earns nothing more.
                if ($user && ! PointsLine::query()->where('tenant_id', $tenant)->where('ref', 'test:'.$case->id)->where('rule', 'test')->exists()) {
                    self::award($entry, $user, 'test', ['ref' => 'test:'.$case->id]);
                }

                return;

            case $action === 'review.test_removed':
                if ($entry->subject_type === 'testquestion') {
                    foreach (self::live($tenant)->where('ref', 'test:'.(int) $entry->subject_id)->where('points', '>', 0)->get() as $line) {
                        self::reverseLine($line, $entry, 'removed');
                    }
                }

                return;
        }
    }

    /** Lines of the company not taken back. */
    private static function live(int $tenant)
    {
        return self::notTakenBack(PointsLine::query()->where('tenant_id', $tenant))->orderBy('id');
    }

    /** Only lines no other line takes back (on the company's reversal index). */
    private static function notTakenBack($query)
    {
        return $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('points_ledger as taken')
            ->whereColumn('taken.tenant_id', 'points_ledger.tenant_id')->whereColumn('taken.reverses_id', 'points_ledger.id'));
    }

    /** The person, when they may earn points and badges in the company: an active account with an active membership, not the Super Admin. */
    public static function eligible(?int $userId, int $tenant): ?User
    {
        if (! $userId) {
            return null;
        }
        $user = User::query()->find($userId);
        if (! $user || $user->is_super_admin || $user->status !== 'active') {
            return null;
        }

        return Membership::query()->where('tenant_id', $tenant)->where('user_id', $userId)->where('status', 'active')->exists() ? $user : null;
    }

    /** @param  array{fact_id?: ?int, card_id?: ?int, task_id?: ?int, ref?: ?string}  $for */
    private static function award(ActivityEntry $entry, User $user, string $rule, array $for): void
    {
        $company = Tenant::query()->find($entry->tenant_id);
        $values = self::values($company);
        $points = $values[$rule];
        if ($points <= 0) {
            return;
        }
        if (isset(self::DAILY[$rule])) {
            // The daily limit counts every line of the rule in the person's day, taken back or not, so undoing and deciding again does not reset it.
            $day = CarbonImmutable::now()->setTimezone(WeeklyEmails::timezone($user))->startOfDay()->utc();
            $today = (int) PointsLine::query()->where('tenant_id', $company->id)->where('user_id', $user->id)->where('rule', $rule)
                ->whereNull('reverses_id')->where('created_at', '>=', $day->toDateTimeString())->sum('points');
            $points = min($points, $values[self::DAILY[$rule]] - $today);
            if ($points <= 0) {
                return;
            }
        }
        PointsLine::query()->create([
            'tenant_id' => $company->id, 'user_id' => $user->id, 'rule' => $rule, 'points' => $points, 'activity_id' => $entry->id,
            'fact_id' => $for['fact_id'] ?? null, 'card_id' => $for['card_id'] ?? null, 'task_id' => $for['task_id'] ?? null, 'ref' => $for['ref'] ?? null,
            'created_at' => now(),
        ]);
    }

    /** Take back one line: a line of its own with the opposite points. The unique index refuses a second one. */
    private static function reverseLine(PointsLine $line, ActivityEntry $entry, string $reason, ?string $ref = null): PointsLine
    {
        return PointsLine::query()->create([
            'tenant_id' => $line->tenant_id, 'user_id' => $line->user_id, 'rule' => $line->rule, 'points' => -$line->points,
            'activity_id' => $entry->id, 'fact_id' => $line->fact_id, 'card_id' => $line->card_id, 'task_id' => $line->task_id,
            'ref' => $ref, 'reverses_id' => $line->id, 'reason' => $reason, 'created_at' => now(),
        ]);
    }

    /**
     * What each line was for, in words (`for` attribute): the fact (attribute
     * and value), the family of a card, a task, a test question. A fixed
     * number of queries.
     *
     * @param  Collection<int, PointsLine>  $lines
     */
    private static function describe(Tenant $company, Collection $lines): void
    {
        $facts = Fact::query()->where('tenant_id', $company->id)->whereIn('id', $lines->pluck('fact_id')->filter()->unique()->all())
            ->get(['id', 'attribute', 'value', 'unit', 'own_value', 'own_unit'])->keyBy('id');
        $cards = Card::query()->where('tenant_id', $company->id)->whereIn('id', $lines->pluck('card_id')->filter()->unique()->all())
            ->with('family:id,name')->get(['id', 'kind', 'catalog_family_id', 'question'])->keyBy('id');
        $tests = TestQuestion::query()->where('tenant_id', $company->id)
            ->whereIn('id', $lines->pluck('ref')->filter(fn ($r) => str_starts_with((string) $r, 'test:'))->map(fn ($r) => (int) substr($r, 5))->unique()->all())
            ->get(['id', 'question'])->keyBy('id');

        foreach ($lines as $line) {
            $fact = $line->fact_id ? $facts->get($line->fact_id) : null;
            $card = $line->card_id ? $cards->get($line->card_id) : null;
            $test = str_starts_with((string) $line->ref, 'test:') ? $tests->get((int) substr($line->ref, 5)) : null;
            $line->setAttribute('for', match (true) {
                $fact !== null => $fact->attribute.': '.$fact->current(),
                $test !== null => 'Test question: '.$test->question,
                $card !== null => ($card->kind === 'added' ? 'A statement' : 'A drafted answer').($card->family?->name ? ' · Family: '.$card->family->name : ''),
                $line->task_id !== null => 'A task',
                default => null,
            });
        }
    }
}
