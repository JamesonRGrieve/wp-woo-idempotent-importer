<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-discount-rules companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooDiscountRules {
    use DateTimeImmutable;

    enum Effect: string
    {
        case Product = 'product';
        case Order = 'order';
        case BuyXGetY = 'buy_x_get_y';
        case Bulk = 'bulk';
        case Tiered = 'tiered';
        case Shipping = 'shipping';
        case Catalog = 'catalog';
    }

    enum Adjustment: string
    {
        case Percent = 'percent';
        case AmountOff = 'amount_off';
        case FixedPrice = 'fixed_price';
    }

    enum CouponPolicy: string
    {
        case Combine = 'combine';
        case NotWithCoupons = 'not_with_coupons';
    }

    final readonly class Tier
    {
        public function __construct(public int $min, public float $value) {}
    }

    final readonly class WeekTime
    {
        public function __construct(public int $day, public int $start, public int $minutes) {}

        public function format(): string
        {
            return '';
        }
    }

    final readonly class Rule
    {
        /** @var list<Tier> */
        public array $tiers;

        /**
         * @param list<int> $products
         * @param list<int> $categories
         * @param list<int> $excludeProducts
         * @param list<int> $getProducts
         * @param list<int> $getCategories
         * @param list<Tier> $tiers
         * @param list<string> $roles
         * @param list<int> $customers
         * @param list<string> $segments
         * @param list<string> $methods
         * @param list<int> $zones
         * @param list<WeekTime> $times
         */
        public function __construct(
            public string $name,
            public Effect $effect,
            public Adjustment $adjustment = Adjustment::Percent,
            public float $value = 0.0,
            public bool $enabled = true,
            public int $priority = 10,
            public bool $exclusive = false,
            public CouponPolicy $coupons = CouponPolicy::Combine,
            public ?string $code = null,
            public ?DateTimeImmutable $from = null,
            public ?DateTimeImmutable $until = null,
            public array $products = [],
            public array $categories = [],
            public array $excludeProducts = [],
            public int $minQuantity = 0,
            public float $minSubtotal = 0.0,
            public int $buy = 0,
            public int $get = 0,
            public array $getProducts = [],
            public array $getCategories = [],
            public ?int $maxApplications = null,
            array $tiers = [],
            public array $roles = [],
            public array $customers = [],
            public array $segments = [],
            public array $methods = [],
            public array $zones = [],
            public ?float $cap = null,
            public ?int $usageLimit = null,
            public ?int $customerLimit = null,
            public ?string $externalId = null,
            public float $minOrder = 0.0,
            public array $times = [],
        ) {
            $this->tiers = $tiers;
        }
    }
}

namespace WooDiscountRules\Wp {
    use WooDiscountRules\Rule;

    final class Rules
    {
        public static function get(int $id): ?Rule
        {
            return null;
        }

        public static function find(string $externalId): ?int
        {
            return null;
        }

        public static function upsert(string $externalId, Rule $rule): int
        {
            return 0;
        }

        public static function remove(string $externalId): bool
        {
            return false;
        }

        /** @param list<string> $segments */
        public static function setSegments(int $userId, array $segments): bool
        {
            return false;
        }

        /** @return list<string> */
        public static function segments(int $userId): array
        {
            return [];
        }
    }
}
