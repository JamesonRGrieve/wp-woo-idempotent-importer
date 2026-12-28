<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `location_stock` field of a mapped variant: its stock at each of the source's locations, kept by the
 * wp-woo-stock-locations companion. Null when the source keeps no stock by location, or the variant tracks none.
 *
 * Each entry is `{key, name, quantity, sellable}`. The key is the location's source id in the companion's form
 * (lowercase letters, digits, - and _). Only the location the source sells online from is sellable, so the
 * companion's sellable sum is the variant's `stock_quantity`, as before; the others are shown on product pages.
 */
final class LocationStockContract
{
    /** @return array{key: string, name: string, quantity: int, sellable: bool} */
    public static function level(string $sourceId, ?string $name, int $quantity, bool $sellable): array
    {
        $key = self::key($sourceId);

        return ['key' => $key, 'name' => $name === null || trim($name) === '' ? $key : trim($name), 'quantity' => $quantity, 'sellable' => $sellable];
    }

    /** A source location id as a companion location key: lowercased, other characters as -, at most 64. */
    public static function key(string $sourceId): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9_-]+/', '-', strtolower($sourceId)), '-');

        return substr($key === '' ? 'location' : $key, 0, 64);
    }

    /**
     * @param list<array{key: string, name: string, quantity: int, sellable: bool}> $levels
     * @return list<array{key: string, name: string, quantity: int, sellable: bool}>|null
     */
    public static function stock(array $levels): ?array
    {
        if ($levels === []) {
            return null;
        }
        usort($levels, self::byKey(...));

        return $levels;
    }

    /**
     * @param array{key: string, name: string, quantity: int, sellable: bool} $a
     * @param array{key: string, name: string, quantity: int, sellable: bool} $b
     */
    private static function byKey(array $a, array $b): int
    {
        return strcmp($a['key'], $b['key']);
    }
}
