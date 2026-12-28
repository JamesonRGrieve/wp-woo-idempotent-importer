<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-composite-products companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooCompositeProducts {
    enum Pricing: string
    {
        case Fixed = 'fixed';
        case PerItem = 'per_item';
    }

    final readonly class Component
    {
        public int $max;

        /**
         * @param list<int> $options
         *
         * @throws \InvalidArgumentException
         */
        public function __construct(
            public string $key,
            public string $title,
            public array $options,
            public bool $optional = false,
            public int $min = 1,
            ?int $max = null,
            public ?int $default = null,
            public float $discount = 0.0,
        ) {}
    }

    final readonly class Composite
    {
        /**
         * @param list<Component> $components
         *
         * @throws \InvalidArgumentException
         */
        public function __construct(
            public array $components,
            public Pricing $pricing = Pricing::PerItem,
        ) {}
    }
}

namespace WooCompositeProducts\Wp {
    use WC_Product;
    use WooCompositeProducts\Composite;

    final class Composites
    {
        public static function get(WC_Product $product): ?Composite
        {
            return null;
        }

        public static function apply(WC_Product $product, ?Composite $composite): bool
        {
            return false;
        }
    }
}
