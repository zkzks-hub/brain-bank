<?php

namespace App\Billing;

use App\Models\Setting;
use App\Models\Subscription;
use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * What a company pays for its usage (docs/BILLING.md): what the work cost,
 * plus the platform's margin. The margin of a day is the one on the contract
 * whose dates cover that day, else the platform default. A company never sees
 * the cost itself, only the price.
 */
final class Pricing
{
    public const DEFAULT_MARGIN = 20.0;

    public const MIN_MARGIN = 0.0;

    public const MAX_MARGIN = 500.0;

    /** The platform default margin, in percent. */
    public static function platformMargin(): float
    {
        $value = Setting::get('billing.margin_percent');

        return is_numeric($value) ? (float) $value : self::DEFAULT_MARGIN;
    }

    /**
     * The margin in force for $company on $day, and where it comes from.
     *
     * @param  Collection<int, Subscription>|null  $contracts  the company's contracts, when already loaded
     * @return array{0: float, 1: 'contract'|'platform'}
     */
    public static function marginOn(Tenant $company, CarbonInterface $day, ?Collection $contracts = null): array
    {
        $contract = self::contractOn($contracts ?? $company->subscriptions, $day);

        return $contract?->margin_percent !== null ? [(float) $contract->margin_percent, 'contract'] : [self::platformMargin(), 'platform'];
    }

    /** The price of $cost for $company at the margin of $day (today by default), unrounded. */
    public static function price(Tenant $company, float $cost, ?CarbonInterface $day = null): float
    {
        [$margin] = self::marginOn($company, $day ?? today());

        return self::apply($cost, $margin);
    }

    public static function apply(float $cost, float $margin): float
    {
        return $cost * (1 + $margin / 100);
    }

    /**
     * The contract whose dates cover $day. A contract ended early still sets the price of the days
     * it was in force, so the status only breaks ties: one that is not ended wins, then the latest start.
     *
     * @param  Collection<int, Subscription>  $contracts
     */
    public static function contractOn(Collection $contracts, CarbonInterface $day): ?Subscription
    {
        $date = $day->format('Y-m-d');

        return $contracts
            ->filter(fn (Subscription $c) => $c->starts_on->format('Y-m-d') <= $date && ($c->ends_on === null || $c->ends_on->format('Y-m-d') >= $date))
            ->sortByDesc(fn (Subscription $c) => ($c->status === 'ended' ? '0' : '1').$c->starts_on->format('Y-m-d').str_pad((string) $c->id, 20, '0', STR_PAD_LEFT))
            ->first();
    }

    /** "20 %", "12.5 %", "0 %": a margin for screens. */
    public static function label(float $margin): string
    {
        return self::plain($margin).' %';
    }

    /** A margin without trailing zeros, for a form field: 20, 12.5, 0. */
    public static function plain(float $margin): string
    {
        $text = number_format($margin, 2, '.', '');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
