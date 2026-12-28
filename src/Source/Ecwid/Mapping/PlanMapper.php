<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * One way a product recurs (an entry of `subscriptionSettings.recurringChargeSettings`) → a selling plan on the product.
 * A subscriber pays the product's price; buying it once may cost more (`oneTimePurchasePrice`), and then the product
 * carries that price and the plan its own. Ecwid gives these entries no id, so a plan is known by how often it bills.
 */
final class PlanMapper implements Mapper
{
    private const VERSION = 1;
    private const INTERVALS = [
        'DAY' => SellingPlanContract::DAY,
        'WEEK' => SellingPlanContract::WEEK,
        'MONTH' => SellingPlanContract::MONTH,
        'YEAR' => SellingPlanContract::YEAR,
    ];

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

    /** @return list<Node> how a product recurs; none when it isn't sold by subscription */
    public static function charges(Node $product): array
    {
        $settings = $product->child('subscriptionSettings');

        return $settings !== null && ($settings->raw()['subscriptionAllowed'] ?? false) === true && ($product->raw()['isGiftCard'] ?? false) !== true
            ? $settings->list('recurringChargeSettings')
            : [];
    }

    /** Whether a product is sold by subscription only. */
    public static function only(Node $product): bool
    {
        return self::charges($product) !== [] && ($product->child('subscriptionSettings')?->raw()['oneTimePurchaseAllowed'] ?? false) !== true;
    }

    /** What a product costs once when that isn't what a subscriber pays; null when it is. */
    public static function oncePrice(Node $product): ?string
    {
        $price = self::charges($product) === [] || self::only($product) ? null : $product->child('subscriptionSettings')?->optionalDecimal('oneTimePurchasePrice');

        return $price === null || Decimal::compare($price, $product->decimal('price')) === 0 ? null : $price;
    }

    public static function gid(int|string $productId, string $interval, int $count): string
    {
        return Fields::id('SellingPlan', "{$productId}-{$interval}-{$count}");
    }

    /** @return array{0: string, 1: int} an Ecwid interval as a plan's, and how many of them */
    public static function every(string $what, string $interval, int $count): array
    {
        return [self::INTERVALS[$interval] ?? throw new Unsupported("{$what} recurs every {$interval}, which no selling plan can."), $count];
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $product = $node->requiredChild('product');
        $charge = $node->requiredChild('charge');
        $title = $product->string('name');
        [$interval, $count] = self::every("\"{$title}\"", $charge->string('recurringInterval'), $charge->optionalInt('recurringIntervalCount') ?? 1);
        $once = self::oncePrice($product);
        $varies = $product->list('combinations') !== [];
        $fee = Fields::setAmount($product->child('subscriptionSettings'), 'signUpFee');
        $warnings = [];
        if ($fee !== null) {
            $warnings[] = "\"{$title}\" adds {$fee} to a subscription's first order; a selling plan can't, so it isn't charged.";
        }
        if ($once !== null && $varies) {
            $warnings[] = "\"{$title}\" costs more bought once ({$once}); with variations that is not mirrored, so both cost the same.";
        }

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            SellingPlanContract::every($interval, $count),
            $interval,
            $count,
            [Fields::productId($product->int('id'))],
            [],
            fixedPrice: $once === null || $varies ? null : $product->decimal('price'),
        ), warnings: $warnings);
    }
}
