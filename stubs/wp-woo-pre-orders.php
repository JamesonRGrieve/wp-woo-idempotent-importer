<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-pre-orders companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooPreOrders {
    use DateTimeImmutable;

    enum Payment: string
    {
        case Upfront = 'upfront';
        case OnRelease = 'on_release';
    }

    final readonly class PreOrder
    {
        public function __construct(
            public ?DateTimeImmutable $releaseDate = null,
            public ?string $message = null,
            public ?int $limit = null,
            public Payment $payment = Payment::Upfront,
            public bool $endsOnRelease = true,
        ) {}
    }
}

namespace WooPreOrders\Wp {
    use WC_Product;
    use WooPreOrders\PreOrder;

    final class PreOrders
    {
        public static function get(WC_Product $product): ?PreOrder
        {
            return null;
        }

        public static function apply(WC_Product $product, ?PreOrder $preOrder): bool
        {
            return false;
        }

        public static function set(int $productId, ?PreOrder $preOrder): bool
        {
            return false;
        }
    }
}
