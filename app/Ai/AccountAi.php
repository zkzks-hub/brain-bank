<?php

namespace App\Ai;

use App\Models\AiBoost;
use App\Models\AiModel;
use App\Models\AiRoute;
use App\Models\Department;
use App\Models\Membership;
use App\Models\Setting;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Model, effort and budget per account (system plan 8.7), for the AI
 * features a person uses directly (Tasks::personal()).
 *
 * A person's settings in a company are their own when the Super Admin set
 * them (memberships.ai_custom), else their department's defaults. Effort is
 * held to the ceiling unless a live boost raises it. When the monthly budget
 * is used, the features pause or drop to Light effort, as set in Settings.
 */
final class AccountAi
{
    public const SETTING = 'ai.budget_spent';

    /** What happens when a person's monthly budget is used. The first is the default. */
    public const MODES = [
        'pause' => 'Pause their AI features until next month',
        'light' => 'Keep going at Light effort',
    ];

    public static function mode(): string
    {
        $mode = (string) Setting::get(self::SETTING, 'pause');

        return array_key_exists($mode, self::MODES) ? $mode : 'pause';
    }

    /** ai_spend ref of a person's budget in one company. */
    public static function ref(int $tenantId, int $userId): string
    {
        return $tenantId.':'.$userId;
    }

    /**
     * The settings that apply to $membership, and where they come from.
     *
     * @return array{model: ?AiModel, effort: ?string, ceiling: ?string, budget: ?float, source: string}
     *                                                                                                    source: own, department or none
     */
    public static function settings(Membership $membership): array
    {
        $holder = $membership->ai_custom ? $membership : $membership->department;
        $source = $membership->ai_custom ? 'own' : ($holder && self::hasDefaults($holder) ? 'department' : 'none');

        return [
            'model' => $holder?->ai_model_id ? $holder->aiModel?->loadMissing('provider') : null,
            'effort' => self::step($holder?->ai_effort),
            'ceiling' => self::step($holder?->ai_effort_ceiling),
            'budget' => $holder?->ai_monthly_usd === null ? null : (float) $holder->ai_monthly_usd,
            'source' => $source,
        ];
    }

    public static function hasDefaults(Membership|Department $holder): bool
    {
        return $holder->ai_model_id !== null || $holder->ai_effort !== null || $holder->ai_effort_ceiling !== null || $holder->ai_monthly_usd !== null;
    }

    /** This month's spend of $membership, boosts left out. */
    public static function spent(Membership $membership): float
    {
        return (float) DB::table('ai_spend')->where('month', Caps::month())->where('scope', 'account')
            ->where('ref', self::ref($membership->tenant_id, $membership->user_id))->value('cost');
    }

    /** @return ?array{spent: float, limit: float, percent: int, state: string} null without a budget */
    public static function budget(Membership $membership, ?array $settings = null): ?array
    {
        $settings ??= self::settings($membership);

        return $settings['budget'] === null ? null : Caps::measure(self::spent($membership), $settings['budget']);
    }

    /** The live boost for $task with money left, the highest effort first. */
    public static function boost(Membership $membership, string $task): ?AiBoost
    {
        return AiBoost::query()->live()->where('membership_id', $membership->id)
            ->where(fn ($query) => $query->whereNull('task')->orWhere('task', $task))
            ->get()->reject(fn (AiBoost $boost) => $boost->used())
            ->sortByDesc(fn (AiBoost $boost) => self::rank($boost->effort))->first();
    }

    /**
     * How one personal run goes: the model to try first (null: the routing),
     * the effort, the boost it runs under, the budget it counts toward, and
     * why it may not run (blocked) or what the person should know (notice).
     *
     * @return array{model: ?AiModel, effort: string, boost: ?AiBoost, budget: ?float, blocked: ?string, notice: ?string}
     */
    public static function plan(Membership $membership, string $task, ?string $asked = null): array
    {
        $settings = self::settings($membership);
        $route = AiRoute::query()->where('task', $task)->first();
        $default = $settings['effort'] ?? self::step($route?->effort) ?? Tasks::get($task)['effort'];
        $asked = self::step($asked);
        $boost = self::boost($membership, $task);
        $notice = null;
        $blocked = null;

        if ($boost) {
            $effort = $asked === null ? $boost->effort : self::lower($asked, self::higher($boost->effort, $settings['ceiling'] ?? 'maximum'));
            $model = $boost->ai_model_id ? $boost->aiModel : $settings['model'];

            return ['model' => $model, 'effort' => $effort, 'boost' => $boost, 'budget' => null, 'blocked' => null,
                'notice' => 'Running on a boost: '.$boost->effortLabel().' effort until '.$boost->expires_at->format('j M, H:i').' UTC.'];
        }

        $effort = $asked ?? $default;
        if ($settings['ceiling'] !== null && self::rank($effort) > self::rank($settings['ceiling'])) {
            $effort = $settings['ceiling'];
            $notice = 'Your effort is limited to '.Providers::EFFORT[$effort].'. Ask for a boost for more.';
        }

        $budget = self::budget($membership, $settings);
        if ($budget && $budget['state'] === 'reached') {
            $amount = '$'.number_format($budget['limit'], 2);
            if (self::mode() === 'pause') {
                $blocked = "Your monthly AI budget of {$amount} is used. Your AI features are paused until next month, or until the Super Admin raises it or someone grants a boost.";
            } else {
                $effort = 'light';
                $notice = "Your monthly AI budget of {$amount} is used, so this ran at Light effort.";
            }
        }

        return ['model' => $settings['model'], 'effort' => $effort, 'boost' => null, 'budget' => $settings['budget'], 'blocked' => $blocked, 'notice' => $notice];
    }

    /**
     * Why $model cannot be a person's or a department's model in $tenant, or null.
     * The data rule (plan 8.4) wins: restating a correction and splitting added text
     * read staff input, so the provider must be allowed internal knowledge, by its own
     * switch and by the company.
     */
    public static function refusal(AiModel $model, Tenant $tenant): ?string
    {
        $provider = $model->provider;

        return match (true) {
            ! $model->active || ! $provider->active => "{$model->label} is switched off.",
            ! $provider->internal_knowledge => "{$provider->name} may not receive internal knowledge, and a person's AI features read it.",
            ! Router::consented($tenant, $provider->id) => "{$tenant->name} has not allowed {$provider->name} to receive its internal knowledge.",
            default => null,
        };
    }

    /**
     * Models a person in $tenant may be given, grouped by provider name: in use,
     * and from a provider the data rule allows for this company.
     *
     * @return \Illuminate\Support\Collection<string, \Illuminate\Support\Collection<int, AiModel>>
     */
    public static function models(Tenant $tenant): \Illuminate\Support\Collection
    {
        return AiModel::query()->with('provider')->where('active', true)
            ->whereHas('provider', fn ($q) => $q->where('active', true)->where('internal_knowledge', true))
            ->whereIn('ai_provider_id', DB::table('ai_consents')->where('tenant_id', $tenant->id)->select('ai_provider_id'))
            ->orderBy('label')->get()->groupBy(fn (AiModel $model) => $model->provider->name)->sortKeys();
    }

    public static function rank(?string $step): int
    {
        $rank = array_search($step, array_keys(Providers::EFFORT), true);

        return $rank === false ? -1 : $rank;
    }

    private static function step(?string $step): ?string
    {
        return array_key_exists((string) $step, Providers::EFFORT) ? $step : null;
    }

    private static function lower(string $a, string $b): string
    {
        return self::rank($a) <= self::rank($b) ? $a : $b;
    }

    private static function higher(string $a, string $b): string
    {
        return self::rank($a) >= self::rank($b) ? $a : $b;
    }
}
