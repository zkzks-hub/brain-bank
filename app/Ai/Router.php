<?php

namespace App\Ai;

use App\Models\AiConsent;
use App\Models\AiModel;
use App\Models\AiRoute;
use App\Models\Tenant;

/**
 * Picks the models a task may run on (system plan 8.1 step 2): the task's
 * main model, then its fallback, each only when it can take the request.
 * A personal run puts the person's own model in front of them.
 * The data rule (8.4) is enforced here, whatever the routing table says:
 * internal work goes only to a provider whose switch is on and, for a
 * company's work, that the company allowed.
 */
final class Router
{
    /**
     * @return array{0: list<array{0: string, 1: AiModel}>, 1: list<string>}
     *                                                                        the usable [route, model] pairs in order, and why the others were left out
     */
    public function candidates(string $task, ?Tenant $tenant, bool $internal, ?AiModel $chosen = null, ?AiModel $preferred = null): array
    {
        if ($chosen) {
            $list = [['chosen', $chosen]];
        } else {
            // A person's own model (plan 8.7) goes first; the task's routing stays behind it.
            $route = AiRoute::query()->with(['mainModel.provider', 'fallbackModel.provider'])->where('task', $task)->first();
            $list = [];
            foreach ([['account', $preferred], ['main', $route?->mainModel], ['fallback', $route?->fallbackModel]] as [$name, $model]) {
                if ($model && ! in_array($model->id, array_map(fn ($pair) => $pair[1]->id, $list), true)) {
                    $list[] = [$name, $model];
                }
            }
            if ($list === []) {
                return [[], ['No model is routed for this task.']];
            }
        }

        $usable = [];
        $reasons = [];
        foreach ($list as [$name, $model]) {
            $reason = $this->refusal($model, $tenant, $internal);
            if ($reason === null) {
                $usable[] = [$name, $model];
            } else {
                $reasons[] = ucfirst($name).': '.$reason;
            }
        }

        return [$usable, $reasons];
    }

    /** Why $model cannot take the request, or null when it can. */
    public function refusal(AiModel $model, ?Tenant $tenant, bool $internal): ?string
    {
        $provider = $model->provider;

        return match (true) {
            $model->active === false => "{$model->label} is switched off.",
            $provider->active === false => "{$provider->name} is switched off.",
            ! $provider->hasKey() => "{$provider->name} has no key saved.",
            $internal && ! $provider->internal_knowledge => "{$provider->name} may not receive internal knowledge.",
            $internal && $tenant && ! self::consented($tenant, $provider->id) => "{$tenant->name} has not allowed {$provider->name} to receive its internal knowledge.",
            default => null,
        };
    }

    public static function consented(Tenant $tenant, int $providerId): bool
    {
        return AiConsent::query()->where('tenant_id', $tenant->id)->where('ai_provider_id', $providerId)->exists();
    }
}
