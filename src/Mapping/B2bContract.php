<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `b2b_group` field of a mapped customer: the customer group they belong to at the source, kept by the
 * wp-woo-b2b-companies companion with its prices and catalog. Null when they are in no group (or the default).
 *
 * - `gid`: the group's source id (the companion's external id), so every member names the same group;
 * - `name`;
 * - `discount`: a percentage off everything not priced below;
 * - `prices`: each `{product_gid, price}`, a fixed price for a mirrored product (its variations take it too), or
 *   `{variant_gid, price}` for one variation;
 * - `catalog`: null for every product, else `{collection_gids, product_gids}`, the only categories and products the group
 *   may see and buy;
 * - `tax_exempt`.
 *
 * The `b2b_company` field is the company they buy for, kept there too: `gid`, `name`, `tax_id` and its registered
 * `address`; null for a customer of their own.
 */
final class B2bContract
{
    /**
     * @param list<array{product_gid?: string, variant_gid?: string, price: float}> $prices
     * @param list<string>|null $catalogCollections
     * @param list<string>|null $catalogProducts
     * @return array{gid: string, name: string, discount: float, prices: list<array{product_gid?: string, variant_gid?: string, price: float}>, catalog: array{collection_gids: list<string>, product_gids?: list<string>}|null, tax_exempt: bool}
     */
    public static function group(string $gid, string $name, float $discount = 0.0, array $prices = [], ?array $catalogCollections = null, bool $taxExempt = false, ?array $catalogProducts = null): array
    {
        usort($prices, self::byTarget(...));
        if ($catalogCollections !== null) {
            $catalogCollections = array_values(array_unique($catalogCollections));
            sort($catalogCollections);
        }

        return [
            'gid' => $gid,
            'name' => trim($name) === '' ? $gid : trim($name),
            'discount' => max(0.0, min(100.0, $discount)),
            'prices' => $prices,
            'catalog' => match (true) {
                $catalogProducts !== null => ['collection_gids' => $catalogCollections ?? [], 'product_gids' => $catalogProducts],
                $catalogCollections !== null => ['collection_gids' => $catalogCollections],
                default => null,
            },
            'tax_exempt' => $taxExempt,
        ];
    }

    /**
     * @param array<string, string> $address in WooCommerce's shape
     *
     * @return array{gid: string, name: string, tax_id: string, address: array<string, string>}
     */
    public static function company(string $gid, string $name, string $taxId, array $address): array
    {
        return ['gid' => $gid, 'name' => trim($name) === '' ? $gid : trim($name), 'tax_id' => trim($taxId), 'address' => $address];
    }

    /**
     * @param array{product_gid?: string, variant_gid?: string, price: float} $a
     * @param array{product_gid?: string, variant_gid?: string, price: float} $b
     */
    private static function byTarget(array $a, array $b): int
    {
        return strcmp($a['variant_gid'] ?? $a['product_gid'] ?? '', $b['variant_gid'] ?? $b['product_gid'] ?? '');
    }
}
