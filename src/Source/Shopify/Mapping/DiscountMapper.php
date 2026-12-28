<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Shopify\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * Code discounts → WooCommerce coupons, one per redeem code. Automatic basic and free-shipping discounts, and a
 * one-code basic discount needing a minimum quantity, → wp-woo-discount-rules rules (Mapping/DiscountRuleContract).
 * Only discounts mirrored exactly are written; anything that would change how a discount behaves is Unsupported.
 */
final class DiscountMapper implements Mapper
{
    private const VERSION = 2;
    private const PERCENT_PLACES = 2;
    private const BASIC = 'DiscountCodeBasic';
    private const FREE_SHIPPING = 'DiscountCodeFreeShipping';
    private const AUTOMATIC_BASIC = 'DiscountAutomaticBasic';
    private const AUTOMATIC_FREE_SHIPPING = 'DiscountAutomaticFreeShipping';
    private const MINIMUM_QUANTITY = 'DiscountMinimumQuantity';
    private const EVERY_COUNTRY = 'DiscountCountryAll';
    private const ALL_BUYERS = 'DiscountBuyerSelectionAll';
    private const SPECIFIC_CUSTOMERS = 'DiscountCustomers';
    private const MINIMUM_SUBTOTAL = 'DiscountMinimumSubtotal';
    private const PRODUCTS = 'DiscountProducts';
    private const COLLECTIONS = 'DiscountCollections';
    private const PERCENTAGE = 'DiscountPercentage';
    private const AMOUNT = 'DiscountAmount';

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
    public function map(Node $node): Desired
    {
        $discount = $node->requiredChild('discount');
        $type = $discount->typename();
        if ($type === self::AUTOMATIC_BASIC || $type === self::AUTOMATIC_FREE_SHIPPING) {
            return self::rules($node, $discount, $type === self::AUTOMATIC_BASIC ? self::itemRule($discount, null) : self::shippingRule($discount));
        }
        if ($type === self::BASIC && $discount->child('minimumRequirement')?->typename() === self::MINIMUM_QUANTITY) {
            $codes = $discount->list('codes');
            if (count($codes) !== 1) {
                throw new Unsupported("\"{$discount->string('title')}\" needs a minimum quantity, so it is a discount rule, and a rule is redeemed by one code; it has " . count($codes) . '.');
            }

            return self::rules($node, $discount, self::itemRule($discount, $codes[0]->string('code')));
        }
        if ($type !== self::BASIC && $type !== self::FREE_SHIPPING) {
            throw new Unsupported("\"{$discount->string('title')}\" is a {$type}; WooCommerce coupons can't express it (see coverage/shopify.md).");
        }
        $fields = [
            'title' => $discount->string('title'),
            'codes' => array_map(static fn(Node $code): string => $code->string('code'), $discount->list('codes')),
            'starts_at' => $discount->string('startsAt'),
            'expires_at' => $discount->optionalString('endsAt'),
            'usage_limit' => $discount->optionalInt('usageLimit'),
            'once_per_customer' => $discount->bool('appliesOncePerCustomer'),
            'emails' => self::customerEmails($discount),
            'minimum_subtotal' => self::minimumSubtotal($discount),
            'free_shipping' => $type === self::FREE_SHIPPING,
            'maximum_shipping_price' => $discount->child('maximumShippingPrice')?->decimal('amount'),
        ];

        return new Desired(Kind::Discount, $node->id(), $type === self::BASIC ? [...$fields, ...self::value($discount)] : [
            ...$fields,
            'discount_type' => 'fixed_cart',
            'amount' => '0',
            'product_gids' => [],
            'variant_gids' => [],
            'collection_gids' => [],
        ]);
    }

    /**
     * A discount written as one wp-woo-discount-rules rule, with no coupon.
     *
     * @param array<string, mixed> $rule
     */
    private static function rules(Node $node, Node $discount, array $rule): Desired
    {
        return new Desired(Kind::Discount, $node->id(), [
            'title' => $discount->string('title'),
            'codes' => [],
            'starts_at' => $discount->string('startsAt'),
            'expires_at' => $discount->optionalString('endsAt'),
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
        ]);
    }

    /**
     * A basic discount as a rule: a percentage off its items, an amount off each of them, or an amount off the
     * order (or off its items together), after a minimum spend or quantity. $code redeems it; null: automatic.
     *
     * @return array<string, mixed>
     */
    private static function itemRule(Node $discount, ?string $code): array
    {
        $title = $discount->string('title');
        self::requireEveryBuyer($discount);
        $value = $discount->requiredChild('customerGets')->requiredChild('value');
        $items = $discount->requiredChild('customerGets')->requiredChild('items');
        $itemType = $items->typename();
        [$effect, $adjustment, $amount] = match ($value->typename()) {
            self::PERCENTAGE => [DiscountRuleContract::PRODUCT, DiscountRuleContract::PERCENT, (float) Decimal::shift($value->decimal('percentage'), self::PERCENT_PLACES)],
            self::AMOUNT => [
                $value->bool('appliesOnEachItem') ? DiscountRuleContract::PRODUCT : DiscountRuleContract::ORDER,
                DiscountRuleContract::AMOUNT_OFF,
                (float) $value->requiredChild('amount')->decimal('amount'),
            ],
            default => throw new Unsupported("\"{$title}\" gives a {$value->typename()}; discount rules can't express it."),
        };

        return DiscountRuleContract::rule(
            $title,
            $effect,
            $adjustment,
            $amount,
            ...self::ruleTerms($discount, $code),
            productGids: $itemType === self::PRODUCTS ? Fields::ids($items, 'products') : [],
            variantGids: $itemType === self::PRODUCTS ? Fields::ids($items, 'productVariants') : [],
            collectionGids: $itemType === self::COLLECTIONS ? Fields::ids($items, 'collections') : [],
        );
    }

    /**
     * Automatic free shipping to every country on any rate, as a rule taking all of the shipping off.
     *
     * @return array<string, mixed>
     */
    private static function shippingRule(Node $discount): array
    {
        $title = $discount->string('title');
        self::requireEveryBuyer($discount);
        if ($discount->requiredChild('destinationSelection')->typename() !== self::EVERY_COUNTRY) {
            throw new Unsupported("\"{$title}\" gives free shipping to some countries only; discount rules can't limit shipping by destination.");
        }
        if ($discount->child('maximumShippingPrice') !== null) {
            throw new Unsupported("\"{$title}\" gives free shipping only on rates up to a price; discount rules can't.");
        }

        return DiscountRuleContract::rule($title, DiscountRuleContract::SHIPPING, DiscountRuleContract::PERCENT, 100.0, ...self::ruleTerms($discount, null));
    }

    /**
     * The terms every rule takes: code, dates, minimum, limits and whether it combines with other discounts.
     *
     * @return array{code: ?string, startsAt: string, endsAt: ?string, minQuantity: int, minSubtotal: float, usageLimit: ?int, customerLimit: ?int, exclusive: bool}
     */
    private static function ruleTerms(Node $discount, ?string $code): array
    {
        $minimum = $discount->child('minimumRequirement');
        $kind = $minimum?->typename();
        $combines = $discount->child('combinesWith');

        return [
            'code' => $code,
            'startsAt' => $discount->string('startsAt'),
            'endsAt' => $discount->optionalString('endsAt'),
            'minQuantity' => $minimum !== null && $kind === self::MINIMUM_QUANTITY ? $minimum->int('greaterThanOrEqualToQuantity') : 0,
            'minSubtotal' => $minimum !== null && $kind === self::MINIMUM_SUBTOTAL ? (float) $minimum->requiredChild('greaterThanOrEqualToSubtotal')->decimal('amount') : 0.0,
            'usageLimit' => $code === null ? null : $discount->optionalInt('usageLimit'),
            'customerLimit' => $code !== null && $discount->bool('appliesOncePerCustomer') ? 1 : null,
            'exclusive' => $combines !== null
                && !$combines->bool('orderDiscounts') && !$combines->bool('productDiscounts') && !$combines->bool('shippingDiscounts'),
        ];
    }

    private static function requireEveryBuyer(Node $discount): void
    {
        $type = $discount->requiredChild('context')->typename();
        if ($type !== self::ALL_BUYERS) {
            throw new Unsupported("\"{$discount->string('title')}\" is for {$type} only; discount rules apply to every customer.");
        }
    }

    /** @return list<string> */
    private static function customerEmails(Node $discount): array
    {
        $context = $discount->requiredChild('context');
        $type = $context->typename();
        if ($type === self::ALL_BUYERS) {
            return [];
        }
        if ($type !== self::SPECIFIC_CUSTOMERS) {
            throw new Unsupported("\"{$discount->string('title')}\" targets {$type}; WooCommerce coupons can only restrict by email.");
        }
        $emails = [];
        foreach ($context->list('customers') as $customer) {
            $email = $customer->child('defaultEmailAddress')?->optionalString('emailAddress');
            if ($email === null) {
                throw new Unsupported("\"{$discount->string('title')}\" is limited to a customer without an email address.");
            }
            $emails[] = strtolower($email);
        }

        return $emails;
    }

    private static function minimumSubtotal(Node $discount): ?string
    {
        $minimum = $discount->child('minimumRequirement');
        if ($minimum === null) {
            return null;
        }
        if ($minimum->typename() !== self::MINIMUM_SUBTOTAL) {
            throw new Unsupported("\"{$discount->string('title')}\" needs a minimum quantity; WooCommerce coupons only support a minimum spend.");
        }

        return $minimum->requiredChild('greaterThanOrEqualToSubtotal')->decimal('amount');
    }

    /** @return array<string, mixed> */
    private static function value(Node $discount): array
    {
        $gets = $discount->requiredChild('customerGets');
        $value = $gets->requiredChild('value');
        $items = $gets->requiredChild('items');
        $itemType = $items->typename();
        $targeted = $itemType === self::PRODUCTS || $itemType === self::COLLECTIONS;
        [$discountType, $amount] = match ($value->typename()) {
            self::PERCENTAGE => ['percent', Decimal::shift($value->decimal('percentage'), self::PERCENT_PLACES)],
            self::AMOUNT => [
                $value->bool('appliesOnEachItem') && $targeted ? 'fixed_product' : 'fixed_cart',
                $value->requiredChild('amount')->decimal('amount'),
            ],
            default => throw new Unsupported("\"{$discount->string('title')}\" gives a {$value->typename()}; WooCommerce coupons can't express it."),
        };

        return [
            'discount_type' => $discountType,
            'amount' => $amount,
            'product_gids' => $itemType === self::PRODUCTS ? Fields::ids($items, 'products') : [],
            'variant_gids' => $itemType === self::PRODUCTS ? Fields::ids($items, 'productVariants') : [],
            'collection_gids' => $itemType === self::COLLECTIONS ? Fields::ids($items, 'collections') : [],
        ];
    }
}
