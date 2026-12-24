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
 * - `catalog`: null for every product, else `{collection_gids}`, the only categories the group may see and buy;
 * - `tax_exempt`.
 */
final class B2bContract
{
    /**
     * @param list<array{product_gid?: string, variant_gid?: string, price: float}> $prices
     * @param list<string>|null $catalogCollections
     * @return array{gid: string, name: string, discount: float, prices: list<array{product_gid?: string, variant_gid?: string, price: float}>, catalog: array{collection_gids: list<string>}|null, tax_exempt: bool}
     */
    public static function group(string $gid, string $name, float $discount = 0.0, array $prices = [], ?array $catalogCollections = null, bool $taxExempt = false): array
    {
        usort($prices, static fn(array $a, array $b): int => strcmp($a['variant_gid'] ?? $a['product_gid'] ?? '', $b['variant_gid'] ?? $b['product_gid'] ?? ''));
        if ($catalogCollections !== null) {
            $catalogCollections = array_values(array_unique($catalogCollections));
            sort($catalogCollections);
        }

        return [
            'gid' => $gid,
            'name' => trim($name) === '' ? $gid : trim($name),
            'discount' => max(0.0, min(100.0, $discount)),
            'prices' => $prices,
            'catalog' => $catalogCollections === null ? null : ['collection_gids' => $catalogCollections],
            'tax_exempt' => $taxExempt,
        ];
    }
}
