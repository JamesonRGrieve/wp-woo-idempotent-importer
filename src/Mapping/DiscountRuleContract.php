<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use IdempotentImporter\Model\Kind;

/**
 * The `rules` field of a mapped discount: the discounts a WooCommerce coupon can't express (automatic discounts,
 * capped ones, several discounts in one promotion), written as rules of the wp-woo-discount-rules companion. A
 * discount with rules writes no coupons; a rule with a `code` is redeemed by that code instead.
 *
 * Each rule:
 * - `name`, and `effect`, `adjustment` as the companion's Effect and Adjustment values; `value` is a percentage
 *   (0–100) or an amount in the store currency.
 * - `code`: the code that redeems it, or null for an automatic rule.
 * - `starts_at`, `ends_at`: ISO 8601, or null.
 * - `product_gids`, `variant_gids`, `collection_gids`: the items it targets (all empty: every item).
 * - `min_quantity`, `min_subtotal`: what the targeted items must reach.
 * - `min_order`: what the whole cart must come to, before discounts.
 * - `times`: the times of the week it applies in, by the shop's clock (time()); empty: always.
 * - `cap`: the most it takes off, or null.
 * - `usage_limit`, `customer_limit`: uses in all and per customer, or null.
 * - `exclusive`: whether it stops other rules applying with it.
 * - `segments`: the customer groups it is for, as identities at the source (a customer's own are `discount_segments`);
 *   empty: everybody.
 * - `buy`, `get` (effect `buy_x_get_y`): for so many targeted units bought, so many of the items on offer
 *   (`get_product_gids`, `get_variant_gids`, `get_collection_gids`; all empty: the targeted ones) are discounted.
 */
final class DiscountRuleContract
{
    public const PRODUCT = 'product';
    public const ORDER = 'order';
    public const SHIPPING = 'shipping';
    public const BUY_X_GET_Y = 'buy_x_get_y';
    public const PERCENT = 'percent';
    public const AMOUNT_OFF = 'amount_off';

    /**
     * A time of the week: from so many minutes after midnight on a day (1 is Monday), for at most a day.
     *
     * @return array{day: int, start: int, minutes: int}
     */
    public static function time(int $day, int $start, int $minutes): array
    {
        return ['day' => $day, 'start' => $start, 'minutes' => $minutes];
    }

    /**
     * @param list<string> $productGids
     * @param list<string> $variantGids
     * @param list<string> $collectionGids
     * @param list<string> $segments
     * @param list<string> $getProductGids
     * @param list<string> $getVariantGids
     * @param list<string> $getCollectionGids
     * @param list<array{day: int, start: int, minutes: int}> $times
     *
     * @return array{name: string, effect: string, adjustment: string, value: float, code: ?string, starts_at: ?string,
     *     ends_at: ?string, product_gids: list<string>, variant_gids: list<string>, collection_gids: list<string>,
     *     min_quantity: int, min_subtotal: float, cap: ?float, usage_limit: ?int, customer_limit: ?int, exclusive: bool,
     *     segments: list<string>, buy: int, get: int, get_product_gids: list<string>, get_variant_gids: list<string>,
     *     get_collection_gids: list<string>, min_order: float, times: list<array{day: int, start: int, minutes: int}>}
     */
    public static function rule(
        string $name,
        string $effect,
        string $adjustment,
        float $value,
        ?string $code = null,
        ?string $startsAt = null,
        ?string $endsAt = null,
        array $productGids = [],
        array $variantGids = [],
        array $collectionGids = [],
        int $minQuantity = 0,
        float $minSubtotal = 0.0,
        ?float $cap = null,
        ?int $usageLimit = null,
        ?int $customerLimit = null,
        bool $exclusive = false,
        array $segments = [],
        int $buy = 0,
        int $get = 0,
        array $getProductGids = [],
        array $getVariantGids = [],
        array $getCollectionGids = [],
        float $minOrder = 0.0,
        array $times = [],
    ): array {
        return [
            'name' => $name,
            'effect' => $effect,
            'adjustment' => $adjustment,
            'value' => $value,
            'code' => $code,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'product_gids' => $productGids,
            'variant_gids' => $variantGids,
            'collection_gids' => $collectionGids,
            'min_quantity' => max(0, $minQuantity),
            'min_subtotal' => max(0.0, $minSubtotal),
            'cap' => $cap !== null && $cap > 0 ? $cap : null,
            'usage_limit' => $usageLimit !== null && $usageLimit > 0 ? $usageLimit : null,
            'customer_limit' => $customerLimit !== null && $customerLimit > 0 ? $customerLimit : null,
            'exclusive' => $exclusive,
            'segments' => $segments,
            'buy' => max(0, $buy),
            'get' => max(0, $get),
            'get_product_gids' => $getProductGids,
            'get_variant_gids' => $getVariantGids,
            'get_collection_gids' => $getCollectionGids,
            'min_order' => max(0.0, $minOrder),
            'times' => $times,
        ];
    }

    /**
     * A discount that is one rule and no coupon, from its start to its end date.
     *
     * @param array{name: string, effect: string, adjustment: string, value: float, code: ?string, starts_at: ?string,
     *     ends_at: ?string, product_gids: list<string>, variant_gids: list<string>, collection_gids: list<string>,
     *     min_quantity: int, min_subtotal: float, cap: ?float, usage_limit: ?int, customer_limit: ?int, exclusive: bool,
     *     segments: list<string>, buy: int, get: int, get_product_gids: list<string>, get_variant_gids: list<string>,
     *     get_collection_gids: list<string>, min_order: float, times: list<array{day: int, start: int, minutes: int}>} $rule
     * @param array<array-key, mixed> $details what the source says of it, kept as meta
     */
    public static function discount(string $gid, array $rule, array $details): Desired
    {
        return new Desired(Kind::Discount, $gid, [
            'title' => $rule['name'],
            'codes' => [],
            'starts_at' => $rule['starts_at'] ?? '',
            'expires_at' => $rule['ends_at'],
            'usage_limit' => null,
            'once_per_customer' => false,
            'emails' => [],
            'minimum_subtotal' => null,
            'free_shipping' => false,
            'discount_type' => 'fixed_cart',
            'amount' => '0',
            'product_gids' => [],
            'variant_gids' => [],
            'collection_gids' => [],
            'rules' => [$rule],
            'discount' => $details,
        ]);
    }
}
