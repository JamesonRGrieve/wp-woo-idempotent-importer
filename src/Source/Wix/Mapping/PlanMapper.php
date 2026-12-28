<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Wix\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * A subscription of a V3 product (`subscriptionDetails.subscriptions`) → a selling plan on the product: every `interval`
 * `frequency`s, for its billing cycles or until cancelled, less its percentage. An amount off is a price of its own here,
 * so a product whose variants cost differently has one plan per variant (offers()).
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

    /** Whether a product is sold by subscription only. */
    public static function only(Node $product): bool
    {
        $details = $product->child('subscriptionDetails');

        return $details !== null && $details->list('subscriptions') !== [] && ($details->raw()['allowOneTimePurchases'] ?? false) !== true;
    }

    /**
     * What a product's subscriptions sell: each on the whole product, or, with an amount off prices that differ, on each
     * variant (`variant`, the variant's identity). `price` is what the amount comes off.
     *
     * @return array<string, array<string, mixed>> by the plan's id
     */
    public static function offers(Node $product): array
    {
        $productId = Fields::sourceId($product);
        $prices = [];
        foreach ($product->list('variants') as $variant) {
            $prices[$variant->string('variantId')] = Decimal::normalise(Fields::moneyOrZero($variant->requiredChild('price'), 'actualPrice'));
        }
        $offers = [];
        foreach ($product->child('subscriptionDetails')?->list('subscriptions') ?? [] as $subscription) {
            $id = $subscription->string('id');
            $offer = ['subscription' => $subscription->raw(), 'product' => $productId, 'variant' => null, 'price' => $prices === [] ? '0' : $prices[array_key_first($prices)]];
            if ($subscription->child('discount')?->optionalDecimal('amountOff') === null || count(array_unique($prices)) < 2) {
                $offers[$id] = $offer;
                continue;
            }
            foreach ($prices as $variantId => $price) {
                $offer['variant'] = Fields::variantId($productId, "{$variantId}");
                $offer['price'] = $price;
                $offers["{$id}:{$variantId}"] = $offer;
            }
        }

        return $offers;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $subscription = $node->requiredChild('subscription');
        $title = $subscription->string('title');
        $frequency = $subscription->string('frequency');
        $interval = self::INTERVALS[$frequency] ?? throw new Unsupported("The subscription \"{$title}\" bills {$frequency}, which says nothing about how often.");
        $discount = $subscription->child('discount');
        $off = $discount?->optionalDecimal('amountOff');
        $price = $off === null ? null : Decimal::subtract($node->string('price'), $off);
        if ($price !== null && Decimal::compare($price, '0') < 0) {
            throw new Unsupported("The subscription \"{$title}\" takes off more than the product costs.");
        }
        $variant = $node->optionalString('variant');

        return new Desired(Kind::SellingPlan, $node->id(), SellingPlanContract::plan(
            $title,
            $interval,
            $subscription->optionalInt('interval') ?? 1,
            $variant === null ? [Fields::productId($node->string('product'))] : [],
            $variant === null ? [] : [$variant],
            discount: (float) ($discount?->optionalDecimal('percentOff') ?? '0'),
            fixedPrice: $price,
            maxCycles: $subscription->optionalInt('billingCycles'),
            enabled: ($subscription->raw()['visible'] ?? true) !== false,
        ));
    }
}
