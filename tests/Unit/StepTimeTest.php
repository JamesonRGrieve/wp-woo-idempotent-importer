<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Sync\OutOfTime;
use IdempotentImporter\Sync\StepTime;
use PHPUnit\Framework\TestCase;

final class StepTimeTest extends TestCase
{
    public function testAStepAddsOnePictureEvenWhenItsTimeIsUp(): void
    {
        $time = new StepTime();
        $time->begin(100.0);

        self::assertFalse(self::stops($time, 100.0));
    }

    public function testNoOtherPictureIsBegunAfterTheDeadline(): void
    {
        $time = new StepTime();
        $time->begin(100.0);
        $time->pictureAdded();

        self::assertFalse(self::stops($time, 99.9));
        self::assertTrue(self::stops($time, 100.0));
    }

    public function testTheNextStepBeginsAnew(): void
    {
        $time = new StepTime();
        $time->begin(100.0);
        $time->pictureAdded();
        $time->begin(200.0);

        self::assertFalse(self::stops($time, 200.0));
    }

    public function testOutsideAStepThereIsNoDeadline(): void
    {
        $time = new StepTime();
        $time->pictureAdded();
        self::assertFalse(self::stops($time, 500.0), 'before the first step');

        $time->begin(100.0);
        $time->pictureAdded();
        $time->end();
        self::assertFalse(self::stops($time, 500.0), 'after a step');
    }

    private static function stops(StepTime $time, float $now): bool
    {
        try {
            $time->beforePicture($now);
        } catch (OutOfTime) {
            return true;
        }

        return false;
    }
}
