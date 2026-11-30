<?php

namespace App\Billing;

use App\Models\AiCall;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * One month of a company's usage at its price (docs/BILLING.md), read from the
 * ledger (ai_calls), so it always matches Usage and cost on the platform.
 *
 * Counted: every request made for the company's work, retries and repairs
 * included, because the money is spent. Not counted: platform work (no
 * company) and the Super Admin's tries (tried_by set). Months follow UTC, like
 * the ledger screens. A "task" is one run: a request and its retries, repairs
 * and fallbacks together.
 */
final class Usage
{
    /** What each kind of work is called on the company's screens and invoices. */
    public const LABELS = [
        'extract_statements' => 'Reading product sources',
        'draft_selection_knowledge' => 'Drafting product answers',
        'restate_correction' => 'Rewording corrections',
        'split_added_text' => 'Sorting added notes',
        'answer' => 'Answering questions',
        'test_answer' => 'Test questions',
        'chat_answer' => 'Answers in Ask',
        'chat_general' => 'General answers in Ask',
        'advisor_answer' => 'Website advisor answers',
    ];

    public static function label(string $task): string
    {
        return self::LABELS[$task] ?? 'Other work';
    }

    /** A Y-m value from a request, or null when it is missing, malformed or in the future. */
    public static function parseMonth(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^(20\d{2})-(0[1-9]|1[0-2])$/', $value)) {
            return null;
        }
        $month = CarbonImmutable::createFromFormat('!Y-m', $value, 'UTC');

        return $month->greaterThan(self::thisMonth()) ? null : $month;
    }

    public static function thisMonth(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->startOfMonth();
    }

    /** A month that has ended, so its usage can no longer change. */
    public static function closed(CarbonImmutable $month): bool
    {
        return $month->lessThan(self::thisMonth());
    }

    /** The company's billable ledger rows in $month. */
    public static function query(Tenant $company, CarbonImmutable $month): Builder
    {
        return AiCall::query()
            ->where('tenant_id', $company->id)
            ->where('created_at', '>=', $month)->where('created_at', '<', $month->addMonth())
            ->whereNull('tried_by');
    }

    /**
     * The month at the company's price. Lines are rounded to the cent one by one and the total
     * is their sum, so an invoice always adds up. People are rounded on their own.
     *
     * @return array{
     *     lines: list<array{task: string, label: string, runs: int, cost: float, amount: float}>,
     *     people: list<array{user_id: ?int, name: string, runs: int, cost: float, amount: float}>,
     *     runs: int, cost: float, amount: float, margins: list<float>
     * }
     */
    public static function month(Tenant $company, CarbonImmutable $month): array
    {
        $rows = self::query($company, $month)->where('cost', '>', 0)
            ->selectRaw('date(created_at) as day, task, user_id, sum(cost) as cost')
            ->groupByRaw('date(created_at), task, user_id')
            ->toBase()->get();

        $contracts = $company->subscriptions()->get();
        $marginOf = [];
        $tasks = [];
        $people = [];
        foreach ($rows as $row) {
            $marginOf[$row->day] ??= Pricing::marginOn($company, CarbonImmutable::parse($row->day, 'UTC'), $contracts)[0];
            $cost = (float) $row->cost;
            $price = Pricing::apply($cost, $marginOf[$row->day]);
            $tasks[$row->task]['cost'] = ($tasks[$row->task]['cost'] ?? 0) + $cost;
            $tasks[$row->task]['price'] = ($tasks[$row->task]['price'] ?? 0) + $price;
            $who = $row->user_id === null ? '' : (string) $row->user_id;
            $people[$who]['cost'] = ($people[$who]['cost'] ?? 0) + $cost;
            $people[$who]['price'] = ($people[$who]['price'] ?? 0) + $price;
        }

        $runsByTask = self::query($company, $month)->where('cost', '>', 0)
            ->selectRaw('task, count(distinct run) as runs')->groupBy('task')->toBase()->pluck('runs', 'task');
        $runsByPerson = self::query($company, $month)->where('cost', '>', 0)
            ->selectRaw('user_id, count(distinct run) as runs')->groupBy('user_id')->toBase()->get()
            ->mapWithKeys(fn ($row) => [$row->user_id === null ? '' : (string) $row->user_id => (int) $row->runs]);

        $lines = collect($tasks)->map(fn (array $sum, string $task) => [
            'task' => $task, 'label' => self::label($task), 'runs' => (int) ($runsByTask[$task] ?? 0),
            'cost' => round($sum['cost'], 6), 'amount' => round($sum['price'], 2),
        ])->sortBy([['amount', 'desc'], ['label', 'asc']])->values()->all();

        $names = User::query()->whereIn('id', array_filter(array_keys($people), fn ($id) => $id !== ''))->pluck('name', 'id');
        $people = collect($people)->map(fn (array $sum, string $id) => [
            'user_id' => $id === '' ? null : (int) $id,
            'name' => $id === '' ? 'Automatic work' : ($names[(int) $id] ?? 'A former member'),
            'runs' => $runsByPerson[$id] ?? 0,
            'cost' => round($sum['cost'], 6), 'amount' => round($sum['price'], 2),
        ])->sortBy([['amount', 'desc'], ['name', 'asc']])->values()->all();

        $margins = array_values(array_unique(array_map('floatval', $marginOf), SORT_REGULAR));
        sort($margins);

        return [
            'lines' => $lines,
            'people' => $people,
            'runs' => array_sum(array_column($lines, 'runs')),
            'cost' => round(array_sum(array_column($lines, 'cost')), 6),
            'amount' => round(array_sum(array_column($lines, 'amount')), 2),
            'margins' => $margins,
        ];
    }
}
