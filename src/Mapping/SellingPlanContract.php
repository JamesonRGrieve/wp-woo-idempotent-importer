<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The fields of a mapped selling plan (Kind::SellingPlan), sold in WooCommerce by the wp-woo-selling-plans companion:
 * buying the products it is offered on every so often. A product or variant with `plan_only` is never sold once.
 */
final class SellingPlanContract
{
    public const DAY = 'day';
    public const WEEK = 'week';
    public const MONTH = 'month';
    public const YEAR = 'year';

    /**
     * @param string $interval day, week, month or year
     * @param int $count it bills every $count intervals
     * @param float $discount a percentage off the product's price
     * @param ?string $fixedPrice a unit's price on the plan, whatever the product's; null for the product's less the discount
     * @param ?int $maxCycles how many billings; null until cancelled
     * @param list<string> $products the products it is offered on, with all their variants
     * @param list<string> $variants the single variants it is offered on
     *
     * @return array<string, mixed>
     */
    public static function plan(string $name, string $interval, int $count, array $products, array $variants, int $trialDays = 0, float $discount = 0.0, ?string $fixedPrice = null, ?int $maxCycles = null, bool $enabled = true): array
    {
        return [
            'name' => $name,
            'interval' => $interval,
            'count' => $count,
            'trial_days' => $trialDays,
            'discount' => $discount,
            'fixed_price' => $fixedPrice,
            'max_cycles' => $maxCycles,
            'products' => $products,
            'variants' => $variants,
            'enabled' => $enabled,
        ];
    }

    /** "Every month", "Every 2 weeks": the name of a plan its source doesn't name, as the companion writes it. */
    public static function every(string $interval, int $count): string
    {
        return $count === 1 ? "Every {$interval}" : "Every {$count} {$interval}s";
    }
}
