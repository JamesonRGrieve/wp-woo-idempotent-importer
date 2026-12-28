<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * A variation of a Square subscription plan → a selling plan offered on the plan's items. Its last phase is the plan: how
 * often it bills, for how many billings, and its price (STATIC: a price of its own; RELATIVE: the items' prices, less at
 * most one percentage discount). A free phase before it is the free trial. Any other earlier phase changes the price
 * partway, which a selling plan can't: Unsupported. A plan Square disabled at the main location is kept but not offered.
 */
final class PlanMapper implements Mapper
{
    private const VERSION = 1;
    private const RELATIVE = 'RELATIVE';
    private const FIXED_PERCENTAGE = 'FIXED_PERCENTAGE';
    private const CADENCES = [
        'DAILY' => [SellingPlanContract::DAY, 1],
        'WEEKLY' => [SellingPlanContract::WEEK, 1],
        'EVERY_TWO_WEEKS' => [SellingPlanContract::WEEK, 2],
        'THIRTY_DAYS' => [SellingPlanContract::DAY, 30],
        'SIXTY_DAYS' => [SellingPlanContract::DAY, 60],
        'NINETY_DAYS' => [SellingPlanContract::DAY, 90],
        'MONTHLY' => [SellingPlanContract::MONTH, 1],
        'EVERY_TWO_MONTHS' => [SellingPlanContract::MONTH, 2],
        'QUARTERLY' => [SellingPlanContract::MONTH, 3],
        'EVERY_FOUR_MONTHS' => [SellingPlanContract::MONTH, 4],
        'EVERY_SIX_MONTHS' => [SellingPlanContract::MONTH, 6],
        'ANNUAL' => [SellingPlanContract::YEAR, 1],
        'EVERY_TWO_YEARS' => [SellingPlanContract::YEAR, 2],
    ];
    /** A trial is counted in days; a trial of months or years is taken as this many, with a warning. */
    private const DAYS = [SellingPlanContract::DAY => 1, SellingPlanContract::WEEK => 7, SellingPlanContract::MONTH => 30, SellingPlanContract::YEAR => 365];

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

    #[\Override]
    public function map(Node $node): Desired
    {
        $data = $node->requiredChild('subscription_plan_variation_data');
        $plan = $node->optionalString('plan_name');
        $name = $data->string('name');
        $name = $plan === null || $plan === $name ? $name : "{$plan}: {$name}";
        $items = $node->strings('eligible_items');
        if ($items === []) {
            throw new Unsupported("\"{$name}\" is not offered on any item that is a product; a selling plan is a way to buy one.");
        }
        $phases = self::phases($data);
        $last = array_pop($phases) ?? throw new Unsupported("\"{$name}\" has no phases, so nothing says how often it bills.");
        $warnings = [];
        $trialDays = 0;
        foreach ($phases as $phase) {
            $price = self::price($phase);
            if ($price === null || !Decimal::isZero($price)) {
                throw new Unsupported("\"{$name}\" changes its price after some billings; a selling plan has one price.");
            }
            [$interval, $count] = self::cadence($name, $phase);
            $trialDays += self::DAYS[$interval] * $count * ($phase->optionalInt('periods') ?? 1);
            if ($interval === SellingPlanContract::MONTH || $interval === SellingPlanContract::YEAR) {
                $warnings[] = "\"{$name}\" has a free trial counted in {$interval}s; it is mirrored as {$trialDays} days.";
            }
        }
        if ($data->optionalInt('monthly_billing_anchor_date') !== null) {
            $warnings[] = "\"{$name}\" bills on a fixed day of the month in Square; here it bills from the day it was bought.";
        }
        [$interval, $count] = self::cadence($name, $last);
        $fixed = self::price($last);

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            $name,
            $interval,
            $count,
            array_map(Fields::itemId(...), $items),
            [],
            $trialDays,
            $fixed === null ? self::discount($name, $node, $last) : 0.0,
            $fixed,
            $last->optionalInt('periods'),
            ($node->raw()['offered'] ?? false) === true,
        ), warnings: $warnings);
    }

    /** @return list<Node> a plan variation's (or a subscription's) phases, in their order */
    public static function phases(Node $data): array
    {
        $phases = $data->list('phases');
        usort($phases, static fn(Node $a, Node $b): int => ($a->optionalInt('ordinal') ?? 0) <=> ($b->optionalInt('ordinal') ?? 0));

        return $phases;
    }

    /** @return array{0: string, 1: int} the interval and how many of them */
    public static function cadence(string $name, Node $phase): array
    {
        $cadence = $phase->string('cadence');

        return self::CADENCES[$cadence] ?? throw new Unsupported("\"{$name}\" bills {$cadence}, which no selling plan can.");
    }

    /** A phase's own price; null when it charges the items' prices. */
    public static function price(Node $phase): ?string
    {
        $pricing = $phase->child('pricing');

        return $pricing?->optionalString('type') === self::RELATIVE
            ? null
            : ($pricing === null ? null : Fields::money($pricing, 'price_money')) ?? Fields::money($phase, 'recurring_price_money');
    }

    /** The percentage a phase takes off the items' prices. */
    public static function discount(string $name, Node $node, Node $phase): float
    {
        $ids = $phase->child('pricing')?->strings('discount_ids') ?? [];
        if ($ids === []) {
            return 0.0;
        }
        foreach ($node->list('discount_objects') as $object) {
            $discount = $object->requiredChild('discount_data');
            if ($ids === [$object->string('id')] && $discount->optionalString('discount_type') === self::FIXED_PERCENTAGE && Fields::money($discount, 'maximum_amount_money') === null) {
                return (float) $discount->decimal('percentage');
            }
        }

        throw new Unsupported("\"{$name}\" takes off something other than one uncapped percentage; a selling plan can't.");
    }
}
