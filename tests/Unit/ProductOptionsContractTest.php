<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\ProductOptionsContract;
use PHPUnit\Framework\TestCase;

final class ProductOptionsContractTest extends TestCase
{
    public function testKeysStayTheSameAndApart(): void
    {
        $key = static fn(string $id): string => ProductOptionsContract::option($id, 'Label', ProductOptionsContract::TEXT, false)['key'];

        self::assertSame('option-7', $key('option-7'));
        self::assertSame('engraving', $key('Engraving'));
        self::assertSame('gift-wrap-' . substr(md5('Gift wrap'), 0, 8), $key('Gift wrap'));
        self::assertNotSame($key('Größe'), $key('Gr?ße'));
        foreach (['Größe', '刻印', '', str_repeat('long name ', 20)] as $id) {
            self::assertMatchesRegularExpression('/^[a-z0-9_-]{1,64}$/', $key($id));
        }
    }

    public function testWhatTheCompanionCannotHoldIsLeftOutWithAWarning(): void
    {
        $text = ProductOptionsContract::option('a', 'Name', ProductOptionsContract::TEXT, true, maxLength: 0);
        $red = ProductOptionsContract::choice('Red');

        [$options, $warnings] = ProductOptionsContract::fit('Mug', [
            $text,
            $text,
            ProductOptionsContract::option('b', ' ', ProductOptionsContract::DATE, false),
            self::choices('none', []),
            self::choices('twice', [$red, $red]),
            self::choices('blank', [$red, ProductOptionsContract::choice(' ')]),
        ], ['Time']);

        self::assertSame([$text], $options);
        self::assertNull($text['max_length'], 'no limit');
        self::assertSame([
            '"Mug": its option "Time" has a type wp-woo-product-options has no field for, so buyers aren\'t asked for it (it is meta).',
            '"Mug": its option "Name" has the same id as another one, so buyers aren\'t asked for it (it is meta).',
            '"Mug": its option "" has no name, so buyers aren\'t asked for it (it is meta).',
            '"Mug": its option "none" has no choices, so buyers aren\'t asked for it (it is meta).',
            '"Mug": its option "twice" has two choices with the same name, so buyers aren\'t asked for it (it is meta).',
            '"Mug": its option "blank" has a choice without a name, so buyers aren\'t asked for it (it is meta).',
        ], $warnings);
        self::assertSame([null, []], ProductOptionsContract::fit('Mug', []));
    }

    /**
     * @param list<array{label: string, price: string, price_type: string}> $choices
     *
     * @return array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}
     */
    private static function choices(string $id, array $choices): array
    {
        return ProductOptionsContract::option($id, $id, ProductOptionsContract::CHOICE, false, $choices);
    }
}
