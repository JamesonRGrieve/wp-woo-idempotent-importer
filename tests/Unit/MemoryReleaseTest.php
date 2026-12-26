<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Sync\MemoryRelease;
use PHPUnit\Framework\TestCase;

final class MemoryReleaseTest extends TestCase
{
    public function testReleasesOnceForEveryFullBatchOfObjects(): void
    {
        $released = 0;
        $memory = new MemoryRelease(static function () use (&$released): void {
            ++$released;
        });
        $after = [];
        for ($object = 1; $object <= MemoryRelease::OBJECTS * 2; ++$object) {
            $memory->afterObject();
            $after[$object] = $released;
        }

        self::assertSame(0, $after[MemoryRelease::OBJECTS - 1]);
        self::assertSame(1, $after[MemoryRelease::OBJECTS]);
        self::assertSame(1, $after[MemoryRelease::OBJECTS * 2 - 1]);
        self::assertSame(2, $after[MemoryRelease::OBJECTS * 2]);
    }
}
