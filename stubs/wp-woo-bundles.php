<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-bundles companion's public API (its README → PHP API), so the importer is analysed
// against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooBundles {
    enum Pricing: string
    {
        case Fixed = 'fixed';
        case Sum = 'sum';
    }

    final readonly class Item
    {
        public function __construct(
            public int $productId,
            public int $quantity = 1,
            public bool $optional = false,
        ) {}
    }

    final readonly class Bundle
    {
        /** @param list<Item> $items */
        public function __construct(
            public array $items,
            public Pricing $pricing = Pricing::Fixed,
            public float $discount = 0.0,
        ) {}
    }
}

namespace WooBundles\Wp {
    use WC_Product;
    use WooBundles\Bundle;

    final class Bundles
    {
        public static function get(WC_Product $product): ?Bundle
        {
            return null;
        }

        public static function apply(WC_Product $product, ?Bundle $bundle): bool
        {
            return false;
        }

        public static function set(int $productId, ?Bundle $bundle): bool
        {
            return false;
        }
    }
}
