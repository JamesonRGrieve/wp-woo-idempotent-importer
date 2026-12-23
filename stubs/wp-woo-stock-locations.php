<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-stock-locations companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooStockLocations {
    final readonly class Location
    {
        public function __construct(
            public string $key,
            public string $name,
            public bool $sellable = true,
            public bool $shown = false,
        ) {}
    }

    final readonly class Locations
    {
        /** @var list<Location> */
        public array $locations;

        /** @param list<Location> $locations */
        public function __construct(array $locations)
        {
            $this->locations = $locations;
        }

        public function get(string $key): ?Location
        {
            return null;
        }

        public function equals(self $other): bool
        {
            return false;
        }
    }

    final readonly class StockLevels
    {
        /** @var array<string, int> */
        public array $levels;

        /** @param array<int|string, int> $levels */
        public function __construct(array $levels = [])
        {
            $this->levels = [];
        }
    }
}

namespace WooStockLocations\Wp {
    use WC_Product;
    use WooStockLocations\Locations;
    use WooStockLocations\StockLevels;

    final class StockLocations
    {
        public static function locations(): Locations
        {
            return new Locations([]);
        }

        public static function setLocations(Locations $locations): bool
        {
            return false;
        }

        public static function levels(WC_Product $product): ?StockLevels
        {
            return null;
        }

        public static function apply(WC_Product $product, ?StockLevels $levels): bool
        {
            return false;
        }
    }
}
