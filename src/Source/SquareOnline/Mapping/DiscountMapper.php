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
 * and its dates and times in the main location's timezone, and its time periods as times of the week (TimePeriod). Square discounts have no code, so there is no coupon.
 * A rule for some customer groups names them as segments, which their members have (CustomerMapper). Buy X get Y is
 * mirrored in the form Square documents: a match set of exactly two sets, of which the rule excludes one (what is
 * bought, at full price) and so discounts the other, each with an exact quantity (1 when it has none).
 * Unsupported, as Square doesn't document what they do to a cart: other exclusions, the deprecated set to discount,
 * other "all of" sets, exact or maximum quantities of a single set, and how an amount is spread over the items; also
 * variable discounts, which staff type in. A deleted rule maps to nothing.
 */
final class DiscountMapper implements Mapper
{
    private const VERSION = 2;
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
        $match = $data->optionalString('match_products_id') ?? throw new Unsupported("\"{$name}\" matches no items.");
        if (($data->optionalString('apply_products_id') ?? $match) !== $match) {
            throw new Unsupported("\"{$name}\" names the items to discount in the way Square has deprecated; how it matches them in a cart isn't documented.");
        }
        $set = $node->child('match_set')?->requiredChild('product_set_data') ?? throw new SourceError("\"{$name}\": its product set {$match} is missing.");
        if ($discount->string('discount_type') !== self::FIXED_PERCENTAGE) {
            throw new Unsupported("\"{$name}\" gives a {$discount->string('discount_type')} discount; only a fixed percentage is mirrored, as Square spreads amounts over the items itself.");
        }
        $exclude = $data->optionalString('exclude_products_id');
        $two = $exclude === null ? null : self::boughtAndGot($name, $node, $set, $exclude);
        if ($two === null && ($set->strings('product_ids_all') !== [] || $set->optionalInt('quantity_exact') !== null || $set->optionalInt('quantity_max') !== null)) {
            throw new Unsupported("\"{$name}\" needs all of some items, or an exact or maximum quantity; Square doesn't document how often such a rule applies.");
        }
        [$products, $variants, $categories] = self::targets($name, $node, $two['bought'] ?? $set);
        [$getProducts, $getVariants, $getCategories] = $two === null ? [[], [], []] : self::targets($name, $node, $two['got']);
        $timezone = $node->optionalString('timezone');
        $startsAt = self::moment($name, $data->optionalString('valid_from_date'), $data->optionalString('valid_from_local_time'), $timezone, false);
        [$firstDay, $times] = self::times($name, $node, count($data->strings('time_period_ids')));
        $repeatsFrom = self::moment($name, $firstDay, null, $timezone, false);
        $startsAt = $repeatsFrom === null || $repeatsFrom <= ($startsAt ?? '') ? $startsAt : $repeatsFrom;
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
                $two === null ? DiscountRuleContract::PRODUCT : DiscountRuleContract::BUY_X_GET_Y,
                DiscountRuleContract::PERCENT,
                (float) $discount->decimal('percentage'),
                startsAt: $startsAt,
                endsAt: $endsAt,
                productGids: $products,
                variantGids: $variants,
                collectionGids: $categories,
                minQuantity: $two === null ? $set->optionalInt('quantity_min') ?? 0 : 0,
                minOrder: (float) (Fields::money($data, 'minimum_order_subtotal_money') ?? '0'),
                cap: ($cap = Fields::money($discount, 'maximum_amount_money')) === null ? null : (float) $cap,
                segments: array_map(static fn(string $id): string => Fields::id('CustomerGroup', $id), $data->strings('customer_group_ids_any')),
                buy: $two === null ? 0 : self::exactly($two['bought']),
                get: $two === null ? 0 : self::exactly($two['got']),
                getProductGids: $getProducts,
                getVariantGids: $getVariants,
                getCollectionGids: $getCategories,
                times: $times,
            )],
        ]);
    }

    /**
     * The day the rule's time periods start to repeat (the first of them), and when in the week they are.
     *
     * @return array{?string, list<array{day: int, start: int, minutes: int}>}
     */
    private static function times(string $name, Node $rule, int $named): array
    {
        $periods = array_map(
            static fn(Node $period): TimePeriod => TimePeriod::read($name, $period->child('time_period_data')?->optionalString('event') ?? ''),
            $rule->has('time_periods') ? $rule->list('time_periods') : [],
        );
        if (count($periods) !== $named) {
            throw new SourceError("\"{$name}\": a time period it names is missing.");
        }
        $days = array_map(static fn(TimePeriod $period): string => $period->firstDay, $periods);

        return [$days === [] ? null : min($days), array_merge(...array_map(static fn(TimePeriod $period): array => $period->times, $periods))];
    }

    /**
     * The two sets of a buy X get Y rule: the one it excludes is bought at full price, the other is discounted.
     *
     * @return array{bought: Node, got: Node}
     */
    private static function boughtAndGot(string $name, Node $rule, Node $match, string $exclude): array
    {
        $ids = $match->strings('product_ids_all');
        $sets = $rule->child('inner_sets');
        $got = array_values(array_diff($ids, [$exclude]));
        $bought = in_array($exclude, $ids, true) ? $sets?->child($exclude)?->child('product_set_data') : null;
        $other = count($ids) === 2 && count($got) === 1 ? $sets?->child($got[0])?->child('product_set_data') : null;
        if ($bought === null || $other === null || ($match->optionalInt('quantity_exact') ?? 1) !== 1 || $match->optionalInt('quantity_min') !== null || $match->optionalInt('quantity_max') !== null) {
            throw new Unsupported("\"{$name}\" excludes some items in another way than buy X get Y; Square doesn't document which of them stay at full price.");
        }
        $everything = false;
        foreach ([$bought, $other] as $set) {
            $everything = $everything || ($set->raw()['all_products'] ?? false) === true;
            if ($set->optionalInt('quantity_min') !== null || $set->optionalInt('quantity_max') !== null) {
                throw new Unsupported("\"{$name}\" is buy X get Y with a minimum or maximum quantity; Square doesn't document how often it applies.");
            }
        }
        if ($everything || array_intersect($bought->strings('product_ids_any'), $other->strings('product_ids_any')) !== []) {
            throw new Unsupported("\"{$name}\" gives a discount on the same items it needs; Square doesn't document how it pairs them.");
        }

        return ['bought' => $bought, 'got' => $other];
    }

    /** How many of the set one application takes: 1 when Square names no quantity. */
    private static function exactly(Node $set): int
    {
        return $set->optionalInt('quantity_exact') ?? 1;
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
