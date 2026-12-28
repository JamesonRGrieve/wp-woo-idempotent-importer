<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline\Mapping;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;

/**
 * A Square pricing rule (an automatic discount) → one wp-woo-discount-rules rule (Mapping/DiscountRuleContract): a
 * fixed percentage off the items, variations or categories of its product set (or every item), once at least the
 * set's minimum quantity is in the cart, with its minimum order subtotal, the discount's maximum amount as a cap,
 * and its dates and times in the main location's timezone. Square discounts have no code, so there is no coupon.
 * Time periods, customer groups, excluded items, a different set to discount (buy X get Y), "all of" sets, exact or
 * maximum quantities, variable discounts and amount discounts are Unsupported. A deleted rule maps to nothing.
 */
final class DiscountMapper implements Mapper
{
    private const VERSION = 1;
    private const FIXED_PERCENTAGE = 'FIXED_PERCENTAGE';
    private const TARGETS = ['ITEM' => 'Item', 'ITEM_VARIATION' => 'ItemVariation', 'CATEGORY' => 'Category'];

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
        if (Fields::isDeleted($node)) {
            return null;
        }
        $data = $node->requiredChild('pricing_rule_data');
        $discount = $node->child('discount_object')?->requiredChild('discount_data');
        $name = $data->optionalString('name') ?? $discount?->optionalString('name') ?? 'Square discount';
        if ($discount === null) {
            throw new Unsupported("\"{$name}\" has no discount to give.");
        }
        if ($data->strings('time_period_ids') !== []) {
            throw new Unsupported("\"{$name}\" applies only at some times of the week; discount rules can't.");
        }
        if ($data->strings('customer_group_ids_any') !== []) {
            throw new Unsupported("\"{$name}\" is for some customer groups only; discount rules apply to every customer.");
        }
        if ($data->optionalString('exclude_products_id') !== null) {
            throw new Unsupported("\"{$name}\" excludes some items; discount rules can't.");
        }
        $match = $data->optionalString('match_products_id') ?? throw new Unsupported("\"{$name}\" matches no items.");
        if (($data->optionalString('apply_products_id') ?? $match) !== $match) {
            throw new Unsupported("\"{$name}\" discounts other items than the ones it needs (buy X get Y); discount rules can't express it.");
        }
        $set = $node->child('match_set')?->requiredChild('product_set_data') ?? throw new SourceError("\"{$name}\": its product set {$match} is missing.");
        if ($set->strings('product_ids_all') !== [] || $set->optionalInt('quantity_exact') !== null || $set->optionalInt('quantity_max') !== null) {
            throw new Unsupported("\"{$name}\" needs all of some items, or an exact or maximum quantity; discount rules can't.");
        }
        if ($discount->string('discount_type') !== self::FIXED_PERCENTAGE) {
            throw new Unsupported("\"{$name}\" gives a {$discount->string('discount_type')} discount; only a fixed percentage is mirrored, as Square spreads amounts over the items itself.");
        }
        [$products, $variants, $categories] = self::targets($name, $node, $set);
        $timezone = $node->optionalString('timezone');
        $startsAt = self::moment($name, $data->optionalString('valid_from_date'), $data->optionalString('valid_from_local_time'), $timezone, false);
        $endsAt = self::moment($name, $data->optionalString('valid_until_date'), $data->optionalString('valid_until_local_time'), $timezone, true);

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
            'discount_type' => 'fixed_cart',
            'amount' => '0',
            'product_gids' => [],
            'variant_gids' => [],
            'collection_gids' => [],
            'rules' => [DiscountRuleContract::rule(
                $name,
                DiscountRuleContract::PRODUCT,
                DiscountRuleContract::PERCENT,
                (float) $discount->decimal('percentage'),
                startsAt: $startsAt,
                endsAt: $endsAt,
                productGids: $products,
                variantGids: $variants,
                collectionGids: $categories,
                minQuantity: $set->optionalInt('quantity_min') ?? 0,
                minSubtotal: (float) (Fields::money($data, 'minimum_order_subtotal_money') ?? '0'),
                cap: ($cap = Fields::money($discount, 'maximum_amount_money')) === null ? null : (float) $cap,
            )],
        ]);
    }

    /**
     * The set's items, variations and categories as identities; none for a set of every product.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function targets(string $name, Node $rule, Node $set): array
    {
        if (($set->raw()['all_products'] ?? false) === true) {
            return [[], [], []];
        }
        $ids = $set->strings('product_ids_any');
        if ($ids === []) {
            throw new Unsupported("\"{$name}\" matches no items.");
        }
        $types = $rule->child('products');
        $targets = ['Item' => [], 'ItemVariation' => [], 'Category' => []];
        foreach ($ids as $id) {
            $type = self::TARGETS[$types?->optionalString($id) ?? ''] ?? throw new Unsupported("\"{$name}\" matches {$id}, which is not an item, a variation or a category Square still has.");
            $targets[$type][] = Fields::id($type, $id);
        }

        return [$targets['Item'], $targets['ItemVariation'], $targets['Category']];
    }

    /**
     * A local date (and time) in the seller's timezone as ISO 8601 UTC. With no time, a start is the beginning
     * of its day and an end the end of its day.
     */
    private static function moment(string $name, ?string $date, ?string $time, ?string $timezone, bool $end): ?string
    {
        if ($date === null) {
            return null;
        }
        try {
            $local = new DateTimeImmutable("{$date} " . ($time ?? '00:00:00'), new DateTimeZone($timezone === null || $timezone === '' ? 'UTC' : $timezone));
        } catch (Exception $e) {
            throw new SourceError("\"{$name}\" has a date Square sent as {$date} {$time}: {$e->getMessage()}");
        }
        if ($end && $time === null) {
            $local = $local->modify('+1 day');
        }

        return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
