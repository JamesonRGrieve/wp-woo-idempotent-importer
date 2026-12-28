<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\HubSpot\Mapping;

use DateInterval;
use Exception;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * How a library product is billed → its selling plan, at its price: how often (`recurringbillingfrequency`) and for how
 * long (`hs_recurring_billing_period`, an ISO 8601 period such as P12M; none is until cancelled). HubSpot's guides don't
 * list the frequency's values, so one not known here is reported and the product is sold once.
 */
final class PlanMapper implements Mapper
{
    private const VERSION = 1;
    private const FREQUENCY = 'recurringbillingfrequency';
    private const TERM = 'hs_recurring_billing_period';
    private const FREQUENCIES = [
        'weekly' => [SellingPlanContract::WEEK, 1],
        'biweekly' => [SellingPlanContract::WEEK, 2],
        'monthly' => [SellingPlanContract::MONTH, 1],
        'quarterly' => [SellingPlanContract::MONTH, 3],
        'per_six_months' => [SellingPlanContract::MONTH, 6],
        'annually' => [SellingPlanContract::YEAR, 1],
        'per_two_years' => [SellingPlanContract::YEAR, 2],
        'per_three_years' => [SellingPlanContract::YEAR, 3],
        'per_four_years' => [SellingPlanContract::YEAR, 4],
        'per_five_years' => [SellingPlanContract::YEAR, 5],
    ];
    private const MONTHS_A_YEAR = 12;
    private const DAYS_A_WEEK = 7;

    #[\Override]
    public function kind(): Kind
    {
        return Kind::SellingPlan;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    /** Whether the product says it is billed again and again. */
    public static function recurs(Node $product): bool
    {
        return Fields::property($product, self::FREQUENCY) !== null || Fields::property($product, self::TERM) !== null;
    }

    /** Whether a plan can bill it, so that it is sold on that plan only. */
    public static function sellable(Node $product): bool
    {
        return isset(self::FREQUENCIES[Fields::property($product, self::FREQUENCY) ?? '']);
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $title = Fields::property($node, 'name') ?? $node->id();
        $frequency = Fields::property($node, self::FREQUENCY) ?? throw new Unsupported("\"{$title}\" bills again and again, but HubSpot doesn't say how often; it is sold once.");
        [$interval, $count] = self::FREQUENCIES[$frequency] ?? throw new Unsupported("\"{$title}\" bills {$frequency}, which isn't known here; it is sold once.");
        $term = Fields::property($node, self::TERM);
        $cycles = $term === null ? null : self::cycles($term, $interval, $count);

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            SellingPlanContract::every($interval, $count),
            $interval,
            $count,
            [Fields::id('Product', Fields::sourceId($node))],
            [],
            maxCycles: $cycles,
        ), warnings: $term !== null && $cycles === null ? ["\"{$title}\" is billed for {$term}, not a whole number of billings; its plan runs until cancelled."] : []);
    }

    /** How many billings a term holds; null when it isn't a whole number of them. */
    private static function cycles(string $term, string $interval, int $count): ?int
    {
        try {
            $period = new DateInterval($term);
        } catch (Exception) {
            return null;
        }
        $months = $period->y * self::MONTHS_A_YEAR + $period->m;
        [$length, $each, $rest] = $interval === SellingPlanContract::WEEK
            ? [$period->d, self::DAYS_A_WEEK * $count, $months]
            : [$months, $count * ($interval === SellingPlanContract::YEAR ? self::MONTHS_A_YEAR : 1), $period->d];

        return $rest === 0 && $length > 0 && $length % $each === 0 ? intdiv($length, $each) : null;
    }
}
