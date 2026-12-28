<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Magento\Mapping;

use IdempotentImporter\Source\Node;
use IdempotentImporter\Support\Decimal;

/**
 * Magento keeps a customer group's prices on each product, as tier prices for one or more of it. This turns the products
 * into each group's price list (B2bContract `prices`): what one costs the group, when that is less than what everybody
 * pays. Only products the importer mirrors are listed: a customer waits for every product of their group's list.
 */
final class GroupPrices
{
    /** What of a product this reads. */
    public const FIELDS = 'id,sku,type_id,status,visibility,price,tier_prices,custom_attributes,extension_attributes[website_ids,configurable_product_links]';

    private const TYPES = ['simple', 'virtual', 'downloadable'];
    private const CONFIGURABLE = 'configurable';
    private const ENABLED = 1;
    private const NOT_VISIBLE_INDIVIDUALLY = 1;
    private const ALL_WEBSITES = 0;

    /**
     * @param list<Node> $products every product of the store
     *
     * @return array<int, list<array{product_gid?: string, variant_gid?: string, price: float}>> customer group id → its prices
     */
    public static function byGroup(array $products, int $websiteId): array
    {
        $sold = array_values(array_filter($products, static fn(Node $product): bool => in_array($websiteId, $product->child('extension_attributes')?->ints('website_ids') ?? [$websiteId], true)));
        $children = [];
        foreach ($sold as $product) {
            if ($product->optionalString('type_id') === self::CONFIGURABLE) {
                foreach ($product->child('extension_attributes')?->ints('configurable_product_links') ?? [] as $child) {
                    $children[$child] = true;
                }
            }
        }
        $groups = [];
        foreach ($sold as $product) {
            $id = $product->int('id');
            $named = [];
            if ($product->optionalInt('visibility') !== self::NOT_VISIBLE_INDIVIDUALLY) {
                $named[] = ['product_gid' => Fields::productId($id)];
            }
            if (isset($children[$id]) && $product->optionalInt('status') === self::ENABLED) {
                $named[] = ['variant_gid' => Fields::variantId($id)];
            }
            if ($named === [] || !in_array($product->optionalString('type_id'), self::TYPES, true)) {
                continue;
            }
            foreach (self::prices($product, $websiteId) as $group => $price) {
                foreach ($named as $name) {
                    $name['price'] = (float) $price;
                    $groups[$group][] = $name;
                }
            }
        }

        return $groups;
    }

    /**
     * Of the products a shared catalog names by SKU, those sold by themselves on the website (a configurable product's
     * variations come with it).
     *
     * @param list<Node> $products every product of the store
     * @param list<string> $skus
     *
     * @return list<string> identities
     */
    public static function catalog(array $products, array $skus, int $websiteId): array
    {
        $named = array_fill_keys(array_map(mb_strtolower(...), $skus), true);
        $gids = [];
        foreach ($products as $product) {
            if (isset($named[mb_strtolower($product->string('sku'))])
                && $product->optionalInt('visibility') !== self::NOT_VISIBLE_INDIVIDUALLY
                && in_array($websiteId, $product->child('extension_attributes')?->ints('website_ids') ?? [$websiteId], true)) {
                $gids[] = Fields::productId($product->int('id'));
            }
        }
        sort($gids);

        return $gids;
    }

    /** @return array<int, string> customer group id → what one of the product costs it, when that is less than for everybody */
    private static function prices(Node $product, int $websiteId): array
    {
        $price = $product->optionalDecimal('price') ?? '0';
        $special = Fields::attribute(Fields::customAttributes($product), 'special_price');
        $everybody = $special !== null && is_numeric($special) && Decimal::compare(Decimal::of($special), $price) < 0 ? Decimal::of($special) : $price;
        $prices = [];
        foreach ($product->list('tier_prices') as $tier) {
            $extension = $tier->child('extension_attributes');
            if (!in_array($extension?->optionalInt('website_id') ?? self::ALL_WEBSITES, [self::ALL_WEBSITES, $websiteId], true)
                || Decimal::compare($tier->optionalDecimal('qty') ?? '1', '1') > 0) {
                continue;
            }
            $percentage = $extension?->optionalDecimal('percentage_value');
            $value = $percentage === null ? $tier->optionalDecimal('value') ?? $price : Decimal::shift(Decimal::product($price, Decimal::subtract('100', $percentage)), -2);
            $group = $tier->int('customer_group_id');
            if (Decimal::compare($value, $prices[$group] ?? $everybody) < 0) {
                $prices[$group] = $value;
            }
        }

        return $prices;
    }
}
