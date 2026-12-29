<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use Closure;
use IdempotentImporter\Mapping\Values;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ValuesTest extends TestCase
{
    public function testAnAmountIsANumberOrNothing(): void
    {
        $values = new Values(['whole' => 3, 'part' => 2.5, 'text' => '7']);

        self::assertSame([3.0, 2.5, 0.0, 0.0], array_map($values->amount(...), ['whole', 'part', 'text', 'missing']));
    }

    /** @return iterable<string, array{mixed, Closure(Values): mixed}> */
    public static function wrong(): iterable
    {
        yield 'a string' => [['x'], static fn(Values $values): string => $values->string('field')];
        yield 'a string or null' => [3, static fn(Values $values): ?string => $values->nullableString('field')];
        yield 'a whole number' => ['3', static fn(Values $values): ?int => $values->nullableInt('field')];
        yield 'strings' => [['a', 1], static fn(Values $values): array => $values->strings('field')];
        yield 'a map' => ['a', static fn(Values $values): array => $values->stringMap('field')];
        yield 'a map of strings' => [['a' => 1], static fn(Values $values): array => $values->stringMap('field')];
        yield 'a record' => ['a', static fn(Values $values): ?Values => $values->record('field')];
        yield 'records' => ['a', static fn(Values $values): array => $values->records('field')];
        yield 'a list of records' => [['a'], static fn(Values $values): array => $values->records('field')];
        yield 'metafields' => [['a' => 'b'], static fn(Values $values): array => $values->metafields('field')];
    }

    /** @param Closure(Values): mixed $read */
    #[DataProvider('wrong')]
    public function testAFieldOfTheWrongTypeIsNamedAndNeverCast(mixed $value, Closure $read): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mapped field "field" is not a');
        $read(new Values(['field' => $value]));
    }
}
