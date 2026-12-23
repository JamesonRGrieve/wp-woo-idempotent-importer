<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Ecwid\EcwidReader;
use IdempotentImporter\Source\Node;

/**
 * A discount coupon → a WooCommerce coupon, when WooCommerce applies it the same way: a percentage off
 * (optionally limited to products and categories), an amount off the whole order, or free shipping, or a
 * percentage or amount with free shipping; with a minimum order subtotal, a single use or once per customer,
 * and its launch and expiration time. An amount off some products (Ecwid doesn't say whether per item or in
 * total), a coupon limited to new or to repeat customers, to some shipping methods, or to the store's front
 * page category (`0`) is Unsupported. Only an active coupon maps; a paused, expired or used-up one maps to
 * nothing, so its coupon is retired. Its name, type and limits are mirrored as meta; the count of orders that
 * used it is volatile and not mirrored.
 *
 * A promotion (an automatic discount) → one wp-woo-discount-rules rule (Mapping/DiscountRuleContract): a percentage or
 * amount off the cart, a percentage off every product or off some products, variations or categories, or off all
 * shipping; from its start to its end date, after a minimum cart subtotal or quantity. A rule counts its minimum over
 * the items it discounts, Ecwid over the whole cart, so a minimum on a promotion for some items is Unsupported, as is
 * everything a rule has no field for. A disabled promotion maps to nothing.
 */
final class DiscountMapper implements Mapper
{
    private const VERSION = 2;
    private const ACTIVE = 'ACTIVE';
    /** Ecwid coupon type → [WooCommerce coupon type, whether it also ships free]. */
    private const TYPES = [
        'PERCENT' => ['percent', false],
        'ABS' => ['fixed_cart', false],
        'SHIPPING' => ['fixed_cart', true],
        'PERCENT_AND_SHIPPING' => ['percent', true],
        'ABS_AND_SHIPPING' => ['fixed_cart', true],
    ];
    private const FIXED_CART = 'fixed_cart';
    private const SHIPPING_ONLY = 'SHIPPING';
    private const ANY_CUSTOMER = 'UNLIMITED';
    private const SINGLE_USE = 'SINGLE';
    private const ONCE_PER_CUSTOMER = 'ONCEPERCUSTOMER';
    private const SINGLE_USE_LIMIT = 1;
    /** Ecwid's store front page category: products shown there, which WooCommerce has no category for. */
    private const FRONT_PAGE_CATEGORY = 0;
    private const DETAILS = ['name', 'discountType', 'usesLimit', 'applicationLimit', 'catalogLimit', 'shippingLimit'];
    private const PROMOTION_DETAILS = ['name', 'discountBase', 'discountType', 'amount', 'triggers', 'targets', 'externalReferenceId'];
    /** What decides whether a promotion applies, or to what, that a rule has no field for. */
    private const TRIGGERS_WITHOUT_A_RULE = [
        'customerGroups', 'maxProductQuantityInCart', 'categories', 'excludedCategories', 'products', 'excludedProducts',
        'combinations', 'excludedCombinations', 'recurring',
    ];
    private const TARGETS_WITHOUT_A_RULE = [
        'excludedCategories', 'excludedProducts', 'excludedCombinations', 'attributes', 'minDiscountedProductQuantity',
        'maxDiscountedProductQuantity', 'shippingMethods',
    ];

    public function kind(): Kind
    {
        return Kind::Discount;
    }

    public function version(): int
    {
        return self::VERSION;
    }

    public function map(Node $node): ?Desired
    {
        return str_contains($node->id(), '/' . EcwidReader::PROMOTION . '/') ? $this->promotion($node) : $this->coupon($node);
    }

    private function promotion(Node $node): ?Desired
    {
        if (($node->raw()['enabled'] ?? null) !== true) {
            return null;
        }
        $name = $node->string('name');
        $triggers = $node->child('triggers');
        $targets = $node->child('targets');
        self::refuse($name, $triggers, self::TRIGGERS_WITHOUT_A_RULE);
        self::refuse($name, $targets, self::TARGETS_WITHOUT_A_RULE);
        [$effect, $adjustment] = self::effect($name, $node->string('discountBase'), $node->string('discountType'));
        [$products, $variants, $categories] = $effect === DiscountRuleContract::PRODUCT ? self::items($name, $targets) : [[], [], []];
        $minQuantity = $triggers?->optionalInt('minProductQuantityInCart') ?? 0;
        $minSubtotal = (float) Fields::decimalOrZero($triggers, 'subtotal');
        if ([...$products, ...$variants, ...$categories] !== [] && ($minQuantity > 1 || $minSubtotal > 0)) {
            throw new Unsupported("\"{$name}\" discounts some items once the whole cart reaches a minimum; a discount rule counts only the items it discounts.");
        }
        $startsAt = Fields::time($triggers, 'startDate');
        $endsAt = Fields::time($triggers, 'endDate');

        return new Desired(Kind::Discount, $node->id(), [
            'title' => $name,
            'codes' => [],
            'starts_at' => $startsAt ?? '',
            'expires_at' => $endsAt,
            'usage_limit' => null,
            'once_per_customer' => false,
            'emails' => [],
            'minimum_subtotal' => null,
            'free_shipping' => false,
            'discount_type' => self::FIXED_CART,
            'amount' => '0',
            'product_gids' => [],
            'variant_gids' => [],
            'collection_gids' => [],
            'rules' => [DiscountRuleContract::rule(
                $name,
                $effect,
                $adjustment,
                (float) Fields::decimalOrZero($node, 'amount'),
                startsAt: $startsAt,
                endsAt: $endsAt,
                productGids: $products,
                variantGids: $variants,
                collectionGids: $categories,
                minQuantity: $minQuantity,
                minSubtotal: $minSubtotal,
            )],
            'discount' => $node->only(self::PROMOTION_DETAILS),
        ]);
    }

    /**
     * What a promotion discounts and how, for the pairs whose meaning Ecwid's reference settles.
     *
     * @return array{0: string, 1: string}
     */
    private static function effect(string $name, string $base, string $type): array
    {
        return match ([$base, $type]) {
            ['SUBTOTAL', 'PERCENT'] => [DiscountRuleContract::ORDER, DiscountRuleContract::PERCENT],
            ['SUBTOTAL', 'ABSOLUTE'] => [DiscountRuleContract::ORDER, DiscountRuleContract::AMOUNT_OFF],
            ['ITEM', 'PERCENT'] => [DiscountRuleContract::PRODUCT, DiscountRuleContract::PERCENT],
            ['SHIPPING', 'PERCENT'] => [DiscountRuleContract::SHIPPING, DiscountRuleContract::PERCENT],
            default => throw new Unsupported("\"{$name}\" is a {$type} promotion on {$base}; no discount rule is known to apply it the same way."),
        };
    }

    /** @param list<string> $fields */
    private static function refuse(string $name, ?Node $conditions, array $fields): void
    {
        foreach ($fields as $field) {
            if (!in_array($conditions?->raw()[$field] ?? null, [null, [], false, 0], true)) {
                throw new Unsupported("\"{$name}\" uses {$field}; a discount rule can't express it.");
            }
        }
    }

    /**
     * The products, variations or categories a promotion on items discounts (all empty: every item). Ecwid doesn't say
     * how lists of different kinds combine, nor what a promotion without any discounts, unless it is marked for all.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function items(string $name, ?Node $targets): array
    {
        if (($targets?->raw()['all'] ?? null) === true) {
            return [[], [], []];
        }
        $given = array_filter(array_intersect_key($targets?->raw() ?? [], ['products' => 1, 'combinations' => 1, 'categories' => 1]), static fn(mixed $ids): bool => !in_array($ids, [null, []], true));
        if ($targets === null || count($given) !== 1) {
            throw new Unsupported("\"{$name}\" doesn't name its items by exactly one of products, variations and categories.");
        }
        if (isset($given['products'])) {
            return [array_map(Fields::productId(...), $targets->ints('products')), [], []];
        }
        if (isset($given['combinations'])) {
            $variants = [];
            foreach ($targets->list('combinations') as $combination) {
                foreach ($combination->strings('combinationIds') as $id) {
                    $variants[] = Fields::variantId($combination->int('productId'), (int) $id);
                }
            }

            return [[], $variants, []];
        }
        $categories = $targets->ints('categories');
        if (in_array(self::FRONT_PAGE_CATEGORY, $categories, true)) {
            throw new Unsupported("\"{$name}\" is limited to the products on the store front page; WooCommerce has no such category.");
        }

        return [[], [], array_map(Fields::categoryId(...), $categories)];
    }

    private function coupon(Node $node): ?Desired
    {
        if ($node->optionalString('status') !== self::ACTIVE) {
            return null;
        }
        $code = $node->string('code');
        $type = $node->string('discountType');
        [$discountType, $freeShipping] = self::TYPES[$type] ?? throw new Unsupported("\"{$code}\" is a {$type} coupon; WooCommerce coupons can't apply it the same way.");
        $catalog = $node->child('catalogLimit');
        $products = $catalog?->ints('products') ?? [];
        $categories = $catalog?->ints('categories') ?? [];
        if ($discountType === self::FIXED_CART && $type !== self::SHIPPING_ONLY && ($products !== [] || $categories !== [])) {
            throw new Unsupported("\"{$code}\" takes an amount off some products; Ecwid doesn't say whether per item or in total, so no WooCommerce coupon type matches it exactly.");
        }
        if (in_array(self::FRONT_PAGE_CATEGORY, $categories, true)) {
            throw new Unsupported("\"{$code}\" is limited to the products on the store front page; WooCommerce has no such category.");
        }
        $customers = $node->optionalString('applicationLimit') ?? self::ANY_CUSTOMER;
        if ($customers !== self::ANY_CUSTOMER) {
            throw new Unsupported("\"{$code}\" is limited to {$customers} customers; a WooCommerce coupon can't tell new customers from repeat ones.");
        }
        if (($node->child('shippingLimit')?->strings('shippingMethods') ?? []) !== []) {
            throw new Unsupported("\"{$code}\" is limited to some shipping methods; a WooCommerce coupon can't be.");
        }
        $uses = $node->optionalString('usesLimit');

        return new Desired(Kind::Discount, $node->id(), [
            'title' => $node->optionalString('name') ?? $code,
            'codes' => [$code],
            'starts_at' => Fields::time($node, 'launchDate') ?? Fields::requiredTime($node, 'creationDate'),
            'expires_at' => Fields::time($node, 'expirationDate'),
            'usage_limit' => $uses === self::SINGLE_USE ? self::SINGLE_USE_LIMIT : null,
            'once_per_customer' => $uses === self::ONCE_PER_CUSTOMER,
            'emails' => [],
            'minimum_subtotal' => Fields::setAmount($node, 'totalLimit'),
            'free_shipping' => $freeShipping,
            'discount_type' => $discountType,
            'amount' => $type === self::SHIPPING_ONLY ? '0' : Fields::decimalOrZero($node, 'discount'),
            'product_gids' => array_map(Fields::productId(...), $products),
            'variant_gids' => [],
            'collection_gids' => array_map(Fields::categoryId(...), $categories),
            'discount' => $node->only(self::DETAILS),
        ]);
    }
}
