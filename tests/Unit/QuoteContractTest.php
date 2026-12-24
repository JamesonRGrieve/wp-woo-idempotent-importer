<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\QuoteContract;
use PHPUnit\Framework\TestCase;

final class QuoteContractTest extends TestCase
{
    public function testTheSharesMakeExactlyTheDiscount(): void
    {
        self::assertSame(['9.67', '9.67', '9.66', '0', '5'], self::amounts(['10', '10', '10', '0'], '1'));
        self::assertSame(['0', '0', '5'], self::amounts(['10', '20'], '30'));
    }

    public function testNothingToDiscount(): void
    {
        self::assertSame(['10', '5'], self::amounts(['10'], '0'));
        self::assertSame(['0', '5'], self::amounts(['0'], '3'), 'no amounts to take it off');
    }

    /**
     * The amounts of these items, and of a shipping line of 5 after them, with the discount taken off.
     *
     * @param list<string> $items
     *
     * @return list<string>
     */
    private static function amounts(array $items, string $discount): array
    {
        $lines = array_map(static fn(string $amount): array => QuoteContract::line(QuoteContract::ITEM, null, null, 'Item', '1', $amount, $amount, true), $items);

        return array_column(QuoteContract::discounted([...$lines, QuoteContract::line(QuoteContract::SHIPPING, null, null, 'Shipping', '1', '5', '5', false)], $discount), 'amount');
    }
}
