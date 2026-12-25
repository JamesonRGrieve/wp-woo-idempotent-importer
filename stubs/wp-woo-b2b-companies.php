<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-b2b-companies companion's public API (its README → PHP API), so the importer is
// analysed against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooB2bCompanies {
    final readonly class Terms
    {
        public function __construct(
            public ?int $netDays = null,
            public bool $taxExempt = false,
            public int $priceListId = 0,
            public int $catalogId = 0,
        ) {}
    }

    final readonly class PriceList
    {
        /** @var array<int, float> */
        public array $prices;

        /** @param array<int, float> $prices */
        public function __construct(
            public string $name,
            public float $discount = 0.0,
            array $prices = [],
            public ?string $externalId = null,
        ) {
            $this->prices = $prices;
        }
    }

    final readonly class Catalog
    {
        /** @var list<int> */
        public array $productIds;
        /** @var list<int> */
        public array $categoryIds;

        /**
         * @param list<int> $productIds
         * @param list<int> $categoryIds
         */
        public function __construct(
            public string $name,
            array $productIds = [],
            array $categoryIds = [],
            public ?string $externalId = null,
        ) {
            $this->productIds = $productIds;
            $this->categoryIds = $categoryIds;
        }
    }

    final readonly class Location
    {
        /** @param array<string, string> $address */
        public function __construct(public string $key, public string $name, public array $address = []) {}
    }

    final readonly class Company
    {
        /**
         * @param list<int> $buyers
         * @param list<Location> $locations
         */
        public function __construct(
            public string $name,
            public array $buyers = [],
            public array $locations = [],
            public int $groupId = 0,
            public Terms $terms = new Terms(),
            public string $taxId = '',
            public ?string $externalId = null,
        ) {}
    }

    final readonly class Group
    {
        public function __construct(
            public string $name,
            public Terms $terms = new Terms(),
            public ?string $externalId = null,
        ) {}
    }
}

namespace WooB2bCompanies\Wp {
    use WooB2bCompanies\Catalog;
    use WooB2bCompanies\Company;
    use WooB2bCompanies\Group;
    use WooB2bCompanies\PriceList;

    final class Store
    {
        public const COMPANY = 'wcb2b_company';
        public const GROUP = 'wcb2b_group';
        public const PRICE_LIST = 'wcb2b_price_list';
        public const CATALOG = 'wcb2b_catalog';

        public static function find(string $type, string $externalId): ?int
        {
            return null;
        }

        public static function upsert(string $type, string $externalId, Company|Group|PriceList|Catalog $record): int
        {
            return 0;
        }

        public static function company(int $id): ?Company
        {
            return null;
        }

        public static function group(int $id): ?Group
        {
            return null;
        }

        public static function priceList(int $id): ?PriceList
        {
            return null;
        }

        public static function save(Company|Group|PriceList|Catalog $record, ?int $id = null): int
        {
            return 0;
        }

        public static function setGroup(int $userId, int $groupId): void {}
    }
}
