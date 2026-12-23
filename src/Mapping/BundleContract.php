<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `bundle` field of a mapped product: what it contains and how it is priced, sold in WooCommerce by the
 * wp-woo-bundles companion. Null when it isn't a bundle.
 *
 * - `items`: each `{variant_gid, sku, quantity, optional}`; a component is named by its mirrored variant's gid
 *   when the source gives one, else by its SKU.
 * - `pricing`: `fixed` (the product's own price) or `sum` (the chosen items' prices less `discount`, a percent).
 */
final class BundleContract
{
    public const FIXED = 'fixed';
    public const SUM = 'sum';

    /** @return array{variant_gid: ?string, sku: ?string, quantity: int, optional: bool} */
    public static function item(?string $variantGid, ?string $sku, int $quantity = 1, bool $optional = false): array
    {
        return ['variant_gid' => $variantGid, 'sku' => $sku, 'quantity' => max(1, $quantity), 'optional' => $optional];
    }

    /**
     * @param list<array{variant_gid: ?string, sku: ?string, quantity: int, optional: bool}> $items
     * @return array{items: list<array{variant_gid: ?string, sku: ?string, quantity: int, optional: bool}>, pricing: string, discount: float}|null
     */
    public static function bundle(array $items, string $pricing = self::FIXED, float $discount = 0.0): ?array
    {
        return $items === [] ? null : ['items' => $items, 'pricing' => $pricing, 'discount' => $pricing === self::SUM ? $discount : 0.0];
    }
}
