<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-catalog-mode companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooCatalogMode {
    final readonly class Flags
    {
        public ?string $priceLabel;
        public ?string $purchaseMessage;

        public function __construct(
            public bool $priceHidden = false,
            ?string $priceLabel = null,
            public bool $purchasable = true,
            ?string $purchaseMessage = null,
            public bool $hidden = false,
        ) {
            $this->priceLabel = $priceLabel;
            $this->purchaseMessage = $purchaseMessage;
        }

        public static function none(): self
        {
            return new self();
        }
    }
}

namespace WooCatalogMode\Wp {
    use WC_Product;
    use WooCatalogMode\Flags;

    final class CatalogMode
    {
        public static function get(WC_Product $product): Flags
        {
            return Flags::none();
        }

        public static function apply(WC_Product $product, Flags $flags): bool
        {
            return false;
        }

        public static function set(int $productId, Flags $flags): bool
        {
            return false;
        }
    }
}
