<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Sync\Mode;
use IdempotentImporter\Sync\RunState;
use PHPUnit\Framework\TestCase;

final class RunStateTest extends TestCase
{
    public function testAnAdvancedRunStartsTheNextKindAtItsFirstPage(): void
    {
        $state = self::state();
        $state->cursor = '300';
        self::assertSame(Kind::Product, $state->current());

        $state->advance();

        self::assertSame(Kind::Order, $state->current());
        self::assertNull($state->cursor);
    }

    public function testARunIsOverAfterItsLastKind(): void
    {
        $state = self::state();
        $state->advance();
        $state->advance();

        self::assertNull($state->current());
    }

    public function testARunIsPausedUntilItsTimeToResume(): void
    {
        $state = self::state();
        self::assertFalse($state->isPaused(1000));

        $state->resumeAt = 1060;

        self::assertTrue($state->isPaused(1059));
        self::assertFalse($state->isPaused(1060));
    }

    private static function state(): RunState
    {
        return new RunState('run-1', Mode::Full, false, [Kind::Product, Kind::Order], '2026-12-26T01:00:00+00:00');
    }
}
