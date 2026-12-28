<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\BigCommerce\BigCommerceReader;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;

/**
 * Coupons (legacy v2 coupons and v3 coupon promotions) → WooCommerce coupons, one per code. Only what a
 * WooCommerce coupon applies exactly is mirrored: a legacy coupon's fixed amount per item, percentage, fixed
 * amount off the order (for the whole store) or free shipping (for the whole store), with its minimum spend,
 * expiry, use limit and once-per-customer limit; a promotion with codes whose one rule takes a percentage or
 * fixed amount off the order, at most after a minimum spend. Promotions a coupon can't express become
 * wp-woo-discount-rules rules (Mapping/DiscountRuleContract): automatic ones, several rules, capped discounts,
 * amounts or percentages off some products, variants or categories, and free shipping everywhere. Everything else
 * (legacy coupons' country or shipping-method restrictions, gift, fixed-price and zone shipping rules, item
 * conditions, customer-group, schedule and address conditions) is Unsupported. A disabled coupon or promotion
 * maps to nothing, so its codes are retired.
 */
final class DiscountMapper implements Mapper
{
    private const VERSION = 2;
    private const UNLIMITED = 0;
    private const ONCE = 1;
    private const PROMOTION_TYPE = 'Promotion';
    private const ENABLED = 'ENABLED';
    private const ALL_CATEGORIES = 0;
    /** Legacy coupon type → WooCommerce discount type, for the types a WooCommerce coupon applies the same way. */
    private const COUPON_TYPES = [
        'per_item_discount' => 'fixed_product',
        'percentage_discount' => 'percent',
        'per_total_discount' => 'fixed_cart',
        'free_shipping' => 'fixed_cart',
    ];
    /** Legacy coupon types that discount the whole order, so they can't be limited to some products. */
    private const ORDER_WIDE_TYPES = ['per_total_discount', 'free_shipping'];
    private const COUPON_DETAILS = ['type', 'applies_to', 'max_uses_per_customer', 'restricted_to', 'shipping_methods'];
    private const PROMOTION_DETAILS = [
        'redemption_type', 'display_name', 'channels', 'rules', 'can_be_used_with_other_promotions', 'currency_code',
        'notifications', 'promotion_category', 'stop',
    ];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Discount;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): ?Desired
    {
        $gid = $node->id();

        return str_contains($gid, '/' . self::PROMOTION_TYPE . '/') ? $this->promotion($node) : $this->coupon($node);
    }

    private function coupon(Node $node): ?Desired
    {
        if (($node->raw()['enabled'] ?? true) === false) {
            return null;
        }
        $name = $node->string('name');
        $type = $node->string('type');
        $discountType = self::COUPON_TYPES[$type] ?? throw new Unsupported("\"{$name}\" is a {$type} coupon; WooCommerce coupons can't apply it the same way.");
        $restricted = $node->child('restricted_to');
        if ($node->strings('shipping_methods') !== [] || ($restricted !== null && $restricted->raw() !== [])) {
            throw new Unsupported("\"{$name}\" is limited to some countries or shipping methods; WooCommerce coupons can't be.");
        }
        $perCustomer = $node->optionalInt('max_uses_per_customer') ?? self::UNLIMITED;
        if ($perCustomer > self::ONCE) {
            throw new Unsupported("\"{$name}\" can be used {$perCustomer} times per customer; WooCommerce coupons limit a customer to once or not at all.");
        }
        [$productIds, $categoryIds] = self::appliesTo($node->child('applies_to'));
        if (in_array($type, self::ORDER_WIDE_TYPES, true) && ($productIds !== [] || $categoryIds !== [])) {
            throw new Unsupported("\"{$name}\" discounts the order only when some products are bought; a WooCommerce cart coupon can't express that.");
        }
        $maxUses = $node->optionalInt('max_uses') ?? self::UNLIMITED;

        return new Desired(Kind::Discount, $node->id(), [
            'title' => $name,
            'codes' => [$node->string('code')],
            'starts_at' => Fields::requiredTime($node, 'date_created'),
            'expires_at' => Fields::time($node, 'expires'),
            'usage_limit' => $maxUses === self::UNLIMITED ? null : $maxUses,
            'once_per_customer' => $perCustomer === self::ONCE,
            'emails' => [],
            'minimum_subtotal' => Fields::setAmount($node, 'min_purchase'),
            'free_shipping' => $type === 'free_shipping',
            'discount_type' => $discountType,
            'amount' => $type === 'free_shipping' ? '0' : Fields::decimalOrZero($node, 'amount'),
            'product_gids' => array_map(Fields::productId(...), $productIds),
            'variant_gids' => [],
            'collection_gids' => array_map(Fields::categoryId(...), $categoryIds),
            'coupon' => Fields::details($node, self::COUPON_DETAILS),
        ]);
    }

    private function promotion(Node $node): ?Desired
    {
        $name = $node->string('name');
        if ($node->string('status') !== self::ENABLED) {
            return null;
        }
        foreach (['shipping_address', 'schedule'] as $limit) {
            if ($node->child($limit) !== null) {
                throw new Unsupported("\"{$name}\" has a {$limit} condition; WooCommerce coupons can't express it.");
            }
        }
        self::requireEveryCustomer($name, $node->child('customer'));
        $rules = $node->list('rules');
        $automatic = $node->string('redemption_type') !== BigCommerceReader::COUPON_PROMOTION;
        $codes = $node->list('codes');
        foreach ($codes as $code) {
            if ($code->child('schedule') !== null || ($code->optionalInt('max_uses') ?? self::UNLIMITED) !== self::UNLIMITED || ($code->optionalInt('max_uses_per_customer') ?? self::UNLIMITED) > self::ONCE) {
                throw new Unsupported("\"{$name}\" has a code with its own schedule or use limits; WooCommerce coupons share their discount's.");
            }
        }
        if ($automatic || count($rules) !== 1 || !self::couponable($rules[0])) {
            return $this->promotionRules($node, $name, $rules, $automatic ? null : $codes);
        }
        [$discountType, $amount] = self::orderDiscount($name, $rules[0]);
        $maxUses = $node->optionalInt('max_uses') ?? self::UNLIMITED;
        if ($maxUses !== self::UNLIMITED && count($codes) > 1) {
            throw new Unsupported("\"{$name}\" limits uses across {$maxUses} codes; WooCommerce limits each coupon on its own.");
        }
        $oncePerCustomer = $codes !== [] && array_filter($codes, static fn(Node $code): bool => $code->optionalInt('max_uses_per_customer') !== self::ONCE) === [];

        return new Desired(Kind::Discount, $node->id(), [
            'title' => $name,
            'codes' => array_map(static fn(Node $code): string => $code->string('code'), $codes),
            'starts_at' => Fields::requiredTime($node, 'start_date'),
            'expires_at' => Fields::time($node, 'end_date'),
            'usage_limit' => $maxUses === self::UNLIMITED ? null : $maxUses,
            'once_per_customer' => $oncePerCustomer,
            'emails' => [],
            'minimum_subtotal' => self::minimumSpend($name, $rules[0]),
            'free_shipping' => false,
            'discount_type' => $discountType,
            'amount' => $amount,
            'product_gids' => [],
            'variant_gids' => [],
            'collection_gids' => [],
            'promotion' => Fields::details($node, self::PROMOTION_DETAILS),
        ]);
    }

    /**
     * A promotion a WooCommerce coupon can't express (automatic, several rules, capped, on items or shipping) as
     * wp-woo-discount-rules rules, one per BigCommerce rule. A coupon promotion's rules are redeemed by its code,
     * so it needs exactly one.
     *
     * @param list<Node> $rules
     * @param list<Node>|null $codes null for an automatic promotion
     */
    private function promotionRules(Node $node, string $name, array $rules, ?array $codes): Desired
    {
        if ($codes !== null && count($codes) !== 1) {
            throw new Unsupported("\"{$name}\" needs discount rules, and a rule is redeemed by one code; it has " . count($codes) . '.');
        }
        $code = $codes === null ? null : $codes[0];
        $maxUses = $node->optionalInt('max_uses') ?? self::UNLIMITED;
        $startsAt = Fields::requiredTime($node, 'start_date');
        $endsAt = Fields::time($node, 'end_date');
        $exclusive = ($node->raw()['can_be_used_with_other_promotions'] ?? true) === false;
        $mapped = [];
        foreach ($rules as $index => $rule) {
            $mapped[] = self::rule(
                count($rules) === 1 ? $name : "{$name} (" . ($index + 1) . ')',
                $rule,
                $code?->string('code'),
                $startsAt,
                $endsAt,
                $maxUses === self::UNLIMITED ? null : $maxUses,
                $code?->optionalInt('max_uses_per_customer'),
                $exclusive,
            );
        }

        return new Desired(Kind::Discount, $node->id(), [
            'title' => $name,
            'codes' => [],
            'starts_at' => $startsAt,
            'expires_at' => $endsAt,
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
            'rules' => $mapped,
            'promotion' => Fields::details($node, self::PROMOTION_DETAILS),
        ]);
    }

    /** Whether the rule is one a WooCommerce cart coupon applies exactly: an uncapped discount off the order. */
    private static function couponable(Node $rule): bool
    {
        $cartValue = $rule->requiredChild('action')->child('cart_value');
        $cart = $rule->child('condition')?->child('cart');

        return $cartValue !== null && !$cartValue->has('maximum_allowed_discount_amount')
            && ($rule->child('condition') === null || ($cart !== null && array_diff(array_keys($cart->raw()), ['minimum_spend']) === []));
    }

    /**
     * One BigCommerce rule as a discount rule: an amount or percentage off the order or off some items, or free
     * shipping everywhere, after at most a minimum spend.
     *
     * @return array<string, mixed>
     */
    private static function rule(string $name, Node $rule, ?string $code, string $startsAt, ?string $endsAt, ?int $usageLimit, ?int $customerLimit, bool $exclusive): array
    {
        $minSubtotal = (float) (self::minimumSpend($name, $rule) ?? '0');
        $action = $rule->requiredChild('action');
        $common = ['code' => $code, 'startsAt' => $startsAt, 'endsAt' => $endsAt, 'minSubtotal' => $minSubtotal,
            'usageLimit' => $usageLimit, 'customerLimit' => $customerLimit, 'exclusive' => $exclusive];
        $cartValue = $action->child('cart_value');
        if ($cartValue !== null) {
            [$adjustment, $value] = self::adjustment($name, $cartValue->requiredChild('discount'));

            return DiscountRuleContract::rule($name, DiscountRuleContract::ORDER, $adjustment, $value, ...$common, cap: self::cap($cartValue));
        }
        $items = $action->child('cart_items');
        if ($items !== null) {
            $extra = array_diff(array_keys($items->raw()), ['discount', 'maximum_allowed_discount_amount', 'as_total', 'items']);
            if ($extra !== []) {
                throw new Unsupported("\"{$name}\" picks which items it discounts or adds items ({$extra[array_key_first($extra)]}); discount rules can't.");
            }
            [$adjustment, $value] = self::adjustment($name, $items->requiredChild('discount'));
            $effect = $adjustment === DiscountRuleContract::AMOUNT_OFF && ($items->raw()['as_total'] ?? false) === true ? DiscountRuleContract::ORDER : DiscountRuleContract::PRODUCT;
            [$products, $variants, $categories] = self::items($name, $items->child('items'));

            return DiscountRuleContract::rule(
                $name,
                $effect,
                $adjustment,
                $value,
                ...$common,
                productGids: $products,
                variantGids: $variants,
                collectionGids: $categories,
                cap: self::cap($items)
            );
        }
        $shipping = $action->child('shipping');
        if ($shipping !== null && ($shipping->raw()['free_shipping'] ?? false) === true && in_array($shipping->raw()['zone_ids'] ?? '*', ['*', []], true)) {
            return DiscountRuleContract::rule($name, DiscountRuleContract::SHIPPING, DiscountRuleContract::PERCENT, 100.0, ...$common);
        }
        throw new Unsupported("\"{$name}\" gives gifts, sets prices or discounts shipping in some zones only; discount rules can't express it.");
    }

    /** @return array{0: string, 1: float} the rule adjustment and value of a BigCommerce discount */
    private static function adjustment(string $name, Node $discount): array
    {
        $percentage = $discount->optionalDecimal('percentage_amount');

        return $percentage !== null
            ? [DiscountRuleContract::PERCENT, (float) $percentage]
            : [DiscountRuleContract::AMOUNT_OFF, (float) ($discount->optionalDecimal('fixed_amount') ?? throw new SourceError("\"{$name}\" has a discount with no amount."))];
    }

    private static function cap(Node $action): ?float
    {
        $cap = $action->optionalDecimal('maximum_allowed_discount_amount');

        return $cap === null ? null : (float) $cap;
    }

    /**
     * The products, variants or categories an item action targets (all empty: every item).
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function items(string $name, ?Node $matcher): array
    {
        if ($matcher === null) {
            return [[], [], []];
        }
        $keys = array_keys($matcher->raw());

        return match ($keys) {
            ['products'] => [array_map(Fields::productId(...), $matcher->ints('products')), [], []],
            ['variants'] => [[], array_map(Fields::variantId(...), $matcher->ints('variants')), []],
            ['categories'] => [[], [], array_map(Fields::categoryId(...), $matcher->ints('categories'))],
            default => throw new Unsupported("\"{$name}\" picks its items by " . implode(', ', $keys) . '; discount rules target products and categories.'),
        };
    }

    /**
     * A legacy coupon's products and categories (category 0 is every product).
     *
     * @return array{0: list<int>, 1: list<int>}
     */
    private static function appliesTo(?Node $appliesTo): array
    {
        $ids = array_values(array_filter($appliesTo?->ints('ids') ?? [], static fn(int $id): bool => $id !== self::ALL_CATEGORIES));

        return match ($appliesTo?->optionalString('entity')) {
            'products' => [$ids, []],
            'categories', null => [[], $ids],
            default => throw new SourceError('A BigCommerce coupon applies to an unknown kind of object.'),
        };
    }

    /** @throws Unsupported when the promotion is limited to some customers */
    private static function requireEveryCustomer(string $name, ?Node $customer): void
    {
        if ($customer === null) {
            return;
        }
        if ($customer->ints('group_ids') !== [] || $customer->ints('excluded_group_ids') !== []
            || ($customer->optionalInt('minimum_order_count') ?? 0) > 0 || $customer->child('segments') !== null) {
            throw new Unsupported("\"{$name}\" is limited to some customers; WooCommerce coupons can only restrict by email.");
        }
    }

    /**
     * The WooCommerce discount type and amount of a rule that takes a percentage or fixed amount off the order.
     *
     * @return array{0: string, 1: string}
     */
    private static function orderDiscount(string $name, Node $rule): array
    {
        $cartValue = $rule->requiredChild('action')->child('cart_value')
            ?? throw new Unsupported("\"{$name}\" discounts items, shipping or gifts; only a discount off the order maps to a WooCommerce coupon.");
        if ($cartValue->has('maximum_allowed_discount_amount')) {
            throw new Unsupported("\"{$name}\" caps its discount; WooCommerce coupons can't.");
        }
        $discount = $cartValue->requiredChild('discount');
        $percentage = $discount->optionalDecimal('percentage_amount');

        return $percentage !== null
            ? ['percent', $percentage]
            : ['fixed_cart', $discount->optionalDecimal('fixed_amount') ?? throw new SourceError("\"{$name}\" has a discount with no amount.")];
    }

    /** The rule's minimum spend, the only condition a WooCommerce coupon can check. */
    private static function minimumSpend(string $name, Node $rule): ?string
    {
        $condition = $rule->child('condition');
        if ($condition === null) {
            return null;
        }
        $cart = $condition->child('cart');
        if ($cart === null || array_diff(array_keys($cart->raw()), ['minimum_spend']) !== []) {
            throw new Unsupported("\"{$name}\" has a condition beyond a minimum spend; WooCommerce coupons can't express it.");
        }

        return $cart->optionalDecimal('minimum_spend');
    }
}
