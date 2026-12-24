<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\CurrencyPrices;
use IdempotentImporter\Wp\Meta\MetaTarget;
use PHPUnit\Framework\TestCase;

final class CurrencyPricesTest extends TestCase
{
    public function testPricesTheSourceDropsGoAndTheShopsOwnStay(): void
    {
        $meta = self::meta(['_price_GBP' => '20']);

        CurrencyPrices::apply($meta, new Values(['currency_prices' => [
            ['currency' => 'USD', 'regular_price' => '31', 'sale_price' => '28'],
            ['currency' => 'EUR', 'regular_price' => '29', 'sale_price' => null],
        ]]));
        self::assertSame(['31', '28', '28'], [$meta->get('_regular_price_USD'), $meta->get('_sale_price_USD'), $meta->get('_price_USD')]);
        self::assertSame(['29', '', '29', '1'], [$meta->get('_regular_price_EUR'), $meta->get('_sale_price_EUR'), $meta->get('_price_EUR'), $meta->get('_wcml_custom_prices_status')]);

        CurrencyPrices::apply($meta, new Values(['currency_prices' => [['currency' => 'EUR', 'regular_price' => '30', 'sale_price' => null]]]));
        self::assertSame([null, null, '30', '20'], [$meta->get('_price_USD'), $meta->get('_regular_price_USD'), $meta->get('_price_EUR'), $meta->get('_price_GBP')]);

        CurrencyPrices::apply($meta, new Values([]));
        self::assertSame([null, '20'], [$meta->get('_price_EUR'), $meta->get('_price_GBP')]);
    }

    /** @param array<string, string> $stored */
    private static function meta(array $stored): MetaTarget
    {
        return new class ($stored) implements MetaTarget {
            /** @param array<string, mixed> $stored */
            public function __construct(private array $stored) {}

            public function get(string $key): mixed
            {
                return $this->stored[$key] ?? null;
            }

            public function set(string $key, string|array $value): void
            {
                $this->stored[$key] = $value;
            }

            public function delete(string $key): void
            {
                unset($this->stored[$key]);
            }
        };
    }
}
