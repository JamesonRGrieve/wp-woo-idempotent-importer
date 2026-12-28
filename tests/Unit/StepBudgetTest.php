<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Sync\StepBudget;
use PHPUnit\Framework\TestCase;

final class StepBudgetTest extends TestCase
{
    public function testAStepStaysWithinWhatPhpLeavesIt(): void
    {
        self::assertSame(StepBudget::SECONDS, StepBudget::of(0, 500.0), 'no limit');
        self::assertSame(StepBudget::SECONDS, StepBudget::of(60, 0.0));
        self::assertSame(StepBudget::SECONDS, StepBudget::of(30, 1.0), 'an ordinary host, the first step of a process');
        self::assertSame(1.5, StepBudget::of(30, 21.0), 'the second step');
        self::assertSame(0.0, StepBudget::of(30, 25.0));
        self::assertSame(7.5, StepBudget::of(10, 0.0), 'a strict host');
    }

    public function testWhatAProcessUsedIsCountedFromItsRequest(): void
    {
        self::assertSame(12.5, StepBudget::used(1000.0, 1012.5));
        self::assertSame(0.0, StepBudget::used(1000.0, 999.0), 'a clock that was set back');
        self::assertSame(0.0, StepBudget::used(null, 1012.5));
    }
}
