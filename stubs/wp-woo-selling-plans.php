<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-selling-plans companion's public API (its README → PHP API), so the importer is analysed
// against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooSellingPlans {
    enum Interval: string
    {
        case Day = 'day';
        case Week = 'week';
        case Month = 'month';
        case Year = 'year';
    }

    final readonly class Plan
    {
        /**
         * @param list<int> $productIds
         *
         * @throws \InvalidArgumentException
         */
        public function __construct(
            public string $name,
            public Interval $interval,
            public int $count = 1,
            public int $trialDays = 0,
            public float $discount = 0.0,
            public ?float $fixedPrice = null,
            public ?int $maxCycles = null,
            public array $productIds = [],
            public bool $enabled = true,
            public ?string $externalId = null,
        ) {}
    }
}

namespace WooSellingPlans\Wp {
    use WC_Product;
    use WooSellingPlans\Plan;

    final class Plans
    {
        public static function get(int $id): ?Plan
        {
            return null;
        }

        public static function find(string $externalId): ?int
        {
            return null;
        }

        public static function only(WC_Product $product): bool
        {
            return false;
        }

        public static function applyOnly(WC_Product $product, bool $only): bool
        {
            return false;
        }

        public static function save(Plan $plan, ?int $id = null): int
        {
            return 0;
        }

        /** @throws \InvalidArgumentException */
        public static function upsert(string $externalId, Plan $plan): int
        {
            return 0;
        }
    }
}
