<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Support\Read;
use PHPUnit\Framework\TestCase;

final class ReadTest extends TestCase
{
    public function testAStringIsReadOnlyFromAString(): void
    {
        self::assertSame('', Read::string(''));
        self::assertSame('7', Read::string('7'));
        self::assertNull(Read::string(7));
        self::assertNull(Read::string(null));
        self::assertNull(Read::string(['7']));
    }

    public function testAScalarIsReadAsText(): void
    {
        self::assertSame('7', Read::scalar(7));
        self::assertSame('1', Read::scalar(true));
        self::assertSame('', Read::scalar(false));
        self::assertNull(Read::scalar(null));
        self::assertNull(Read::scalar([7]));
    }

    public function testAnEmptyStringIsNotFilled(): void
    {
        self::assertSame('a', Read::filled('a'));
        self::assertSame('0', Read::filled('0'));
        self::assertNull(Read::filled(''));
        self::assertNull(Read::filled(7));
    }

    public function testTextIsAFilledStringOrANumberAsADecimal(): void
    {
        self::assertSame('a', Read::text('a'));
        self::assertSame('7', Read::text(7));
        self::assertSame('0.5', Read::text(0.5));
        self::assertNull(Read::text(''));
        self::assertNull(Read::text(true));
        self::assertNull(Read::text(null));
    }

    public function testTrueAndFalseAreSpelledOut(): void
    {
        self::assertSame('true', Read::spelled(true));
        self::assertSame('false', Read::spelled(false));
        self::assertSame('7', Read::spelled(7));
        self::assertSame('a', Read::spelled('a'));
        self::assertNull(Read::spelled(''));
        self::assertNull(Read::spelled(null));
    }

    public function testOnlyAnIntegerIsWhole(): void
    {
        self::assertSame(7, Read::whole(7));
        self::assertNull(Read::whole('7'));
        self::assertNull(Read::whole(7.0));
    }

    public function testOnlyTrueAndFalseAreBooleans(): void
    {
        self::assertTrue(Read::bool(true));
        self::assertFalse(Read::bool(false));
        self::assertNull(Read::bool(1));
        self::assertNull(Read::bool('true'));
        self::assertNull(Read::bool(null));
    }

    public function testAWholeNumberIsZeroWhenThereIsNone(): void
    {
        self::assertSame(7, Read::int('7'));
        self::assertSame(7, Read::int(7.9));
        self::assertSame(0, Read::int('a'));
        self::assertSame(0, Read::int(null));
        self::assertSame(0, Read::int([7]));
    }

    public function testANumberIsReadFromANumberOrItsText(): void
    {
        self::assertSame(7.0, Read::number(7));
        self::assertSame(0.5, Read::number('0.5'));
        self::assertNull(Read::number('a'));
        self::assertNull(Read::number(true));
        self::assertNull(Read::number(null));
    }

    public function testOnlyArraysAreKeptAsAList(): void
    {
        self::assertSame([['x' => 1], []], Read::arrays(['a' => ['x' => 1], 'b' => 'y', 'c' => []]));
        self::assertSame([], Read::arrays(null));
    }

    public function testWhatIsNoArrayIsReadAsAnEmptyOne(): void
    {
        self::assertSame(['a' => 1], Read::array(['a' => 1]));
        self::assertSame([], Read::array('a'));
        self::assertSame([], Read::array(null));
    }

    public function testOnlyStringsAreKeptUnderTheirKeys(): void
    {
        self::assertSame(['a' => 'x', 3 => ''], Read::strings(['a' => 'x', 'b' => 1, 3 => '', 4 => null, 5 => ['y']]));
        self::assertSame([], Read::strings('x'));
    }
}
