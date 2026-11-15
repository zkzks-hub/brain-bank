<?php

namespace App\Ai;

use App\Models\ActivityEntry;
use App\Models\AiCall;
use App\Models\AiCap;
use App\Models\AiProvider;
use App\Models\Tenant;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Monthly spending caps (system plan 8.5): overall, per provider, per task
 * and per company, in US dollars. A cap alerts at 80 % and stops new requests
 * at 100 %: TaskRunner asks blocking() before every request it sends, so the
 * request that crosses the line still finishes and the next one is stopped.
 *
 * The month's spend per scope lives in ai_spend, added to in the same
 * transaction as each ledger row, so a check reads a few small rows.
 */
final class Caps
{
    public const SCOPES = [
        'overall' => 'All AI work',
        'provider' => 'Providers',
        'task' => 'Tasks',
        'company' => 'Companies',
    ];

    public static function month(): string
    {
        return now()->format('Y-m');
    }

    public static function alertPercent(): int
    {
        return (int) config('ai.cap_alert', 80);
    }

    /**
     * The scopes one request falls under: [scope, ref] pairs. $account: the
     * person's budget ref (AccountAi::ref) for a personal request outside a boost;
     * it has no cap row, only a spend row the budget is checked against.
     */
    public static function keys(?int $tenantId, ?int $providerId, string $task, ?string $account = null): array
    {
        return array_values(array_filter([
            ['overall', ''],
            $providerId ? ['provider', (string) $providerId] : null,
            ['task', $task],
            $tenantId ? ['company', (string) $tenantId] : null,
            $account !== null ? ['account', $account] : null,
        ]));
    }

    /**
     * Why a request may not be sent now, or null when it may.
     *
     * @return ?array{scope: string, message: string}
     */
    public function blocking(?int $tenantId, ?int $providerId, string $task): ?array
    {
        $keys = self::keys($tenantId, $providerId, $task);
        $caps = $this->rows(AiCap::query(), $keys)->get()->keyBy(fn (AiCap $cap) => $cap->scope.':'.$cap->ref);
        if ($caps->isEmpty()) {
            return null;
        }
        $spent = $this->rows(DB::table('ai_spend')->where('month', self::month()), $keys)
            ->get()->mapWithKeys(fn ($row) => [$row->scope.':'.$row->ref => (float) $row->cost]);

        // The widest scope first: when everything is stopped, say so.
        foreach ($keys as [$scope, $ref]) {
            $cap = $caps[$scope.':'.$ref] ?? null;
            if ($cap && ($spent[$scope.':'.$ref] ?? 0.0) >= (float) $cap->monthly_usd) {
                return ['scope' => $scope, 'message' => 'The monthly cap of '.self::name($scope, $ref)
                    .' ($'.number_format((float) $cap->monthly_usd, 2).') is reached. New requests are stopped until next month or a higher cap.'];
            }
        }

        return null;
    }

    /**
     * Adds a ledger row's cost to this month's spend. Called inside the
     * transaction that writes the row: the upsert locks each spend row until
     * the commit, so two calls crossing a line at once are counted in order
     * and the line is logged once.
     */
    public function add(AiCall $call): void
    {
        $cost = (float) $call->cost;
        if ($cost <= 0) {
            return;
        }
        $month = $call->created_at?->format('Y-m') ?? self::month();
        // A Super Admin's try on a person counts toward the caps, not the person's budget.
        $account = $call->personal && ! $call->ai_boost_id && ! $call->tried_by && $call->tenant_id && $call->user_id
            ? AccountAi::ref($call->tenant_id, $call->user_id) : null;
        $keys = self::keys($call->tenant_id, $call->ai_provider_id, $call->task, $account);
        foreach ($keys as [$scope, $ref]) {
            DB::insert('insert into ai_spend (month, scope, ref, cost, calls) values (?, ?, ?, ?, 1)
                on duplicate key update cost = cost + ?, calls = calls + 1', [$month, $scope, $ref, $cost, $cost]);
        }
        if ($month !== self::month()) {
            return;
        }

        $caps = $this->rows(AiCap::query(), $keys)->get();
        if ($caps->isEmpty()) {
            return;
        }
        $spent = $this->rows(DB::table('ai_spend')->where('month', $month), $keys)
            ->get()->mapWithKeys(fn ($row) => [$row->scope.':'.$row->ref => (float) $row->cost]);
        foreach ($caps as $cap) {
            $after = $spent[$cap->scope.':'.$cap->ref] ?? 0.0;
            $before = $after - $cost;
            $limit = (float) $cap->monthly_usd;
            foreach (['ai.cap_reached' => $limit, 'ai.cap_alert' => $limit * self::alertPercent() / 100] as $action => $line) {
                if ($limit > 0 && $before < $line && $after >= $line) {
                    ActivityEntry::record($action, subject: $cap, after: [
                        'cap' => self::name($cap->scope, $cap->ref),
                        'month' => $month,
                        'spent' => '$'.number_format($after, 2),
                        'limit' => '$'.number_format($limit, 2),
                    ], kind: 'system');
                    break; // one entry per call: reaching the cap says more than the alert
                }
            }
        }
    }

    /**
     * Every cap with this month's spend, for the screens.
     *
     * @return Collection<int, array{cap: AiCap, name: string, spent: float, limit: float, percent: int, state: string}>
     */
    public function status(): Collection
    {
        $spent = DB::table('ai_spend')->where('month', self::month())->get()
            ->mapWithKeys(fn ($row) => [$row->scope.':'.$row->ref => (float) $row->cost]);

        return AiCap::query()->get()
            ->sortBy(fn (AiCap $cap) => array_search($cap->scope, array_keys(self::SCOPES), true).':'.$cap->ref)
            ->map(function (AiCap $cap) use ($spent) {
                $used = $spent[$cap->scope.':'.$cap->ref] ?? 0.0;

                return ['cap' => $cap, 'name' => self::name($cap->scope, $cap->ref)] + self::measure($used, (float) $cap->monthly_usd);
            })->values();
    }

    /** Caps at or past the alert line this month, for the banner on the AI screens. */
    public function alerts(): Collection
    {
        return $this->status()->filter(fn (array $row) => $row['state'] !== 'ok')->values();
    }

    /** @return array{spent: float, limit: float, percent: int, state: string} state: ok, alert, reached */
    public static function measure(float $spent, float $limit): array
    {
        $percent = $limit > 0 ? (int) floor($spent / $limit * 100) : 100;
        $state = $spent >= $limit ? 'reached' : ($percent >= self::alertPercent() ? 'alert' : 'ok');

        return ['spent' => $spent, 'limit' => $limit, 'percent' => $percent, 'state' => $state];
    }

    /** The cap's scope in words: "All AI work", "DeepSeek", "Answer a question", "RFID Canada". */
    public static function name(string $scope, string $ref): string
    {
        return match ($scope) {
            'overall' => self::SCOPES['overall'],
            'provider' => AiProvider::query()->whereKey($ref)->value('name') ?? 'Provider '.$ref,
            'task' => Tasks::exists($ref) ? Tasks::get($ref)['label'] : $ref,
            'company' => Tenant::query()->whereKey($ref)->value('name') ?? 'Company '.$ref,
            default => $scope,
        };
    }

    private function rows($query, array $keys)
    {
        return $query->where(function ($q) use ($keys) {
            foreach ($keys as [$scope, $ref]) {
                $q->orWhere(fn ($q) => $q->where('scope', $scope)->where('ref', $ref));
            }
        });
    }
}
