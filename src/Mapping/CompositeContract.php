<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `composite` field of a mapped product: slots that each offer a choice of products, sold in WooCommerce by the
 * wp-woo-composite-products companion. Null when the product offers no such choice (one with fixed contents is a `bundle`,
 * BundleContract).
 *
 * - `components`: each slot's `skus` to choose from, the one chosen by default, how many of it go in, whether the slot may
 *   stay empty, and a percentage off its products.
 * - `pricing`: `fixed` (the product's own price, whatever is chosen) or `per_item` (its price plus the chosen products').
 */
final class CompositeContract
{
    public const FIXED = 'fixed';
    public const PER_ITEM = 'per_item';

    /**
     * @param list<string> $skus
     *
     * @return array{key: string, title: string, skus: list<string>, default: ?string, quantity: int, optional: bool, discount: float}
     */
    public static function component(string $key, string $title, array $skus, ?string $default = null, int $quantity = 1, bool $optional = false, float $discount = 0.0): array
    {
        return ['key' => $key, 'title' => $title, 'skus' => $skus, 'default' => $default, 'quantity' => max(1, $quantity), 'optional' => $optional, 'discount' => $discount];
    }

    /**
     * @param list<array{key: string, title: string, skus: list<string>, default: ?string, quantity: int, optional: bool, discount: float}> $components
     *
     * @return array{components: list<array{key: string, title: string, skus: list<string>, default: ?string, quantity: int, optional: bool, discount: float}>, pricing: string}|null
     */
    public static function composite(array $components, string $pricing): ?array
    {
        return $components === [] ? null : ['components' => $components, 'pricing' => $pricing];
    }
}
