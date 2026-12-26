<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Sync\Mode;
use IdempotentImporter\Sync\Outcome;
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

    public function testAStepOutOfTimeInTheMiddleOfAPageIsTakenUpThere(): void
    {
        $state = self::state();
        $state->turnTo('100');
        $state->markHandled('gid://ecwid/Product/1');
        $state->markHandled('gid://ecwid/Product/2');
        $state->counts->add(Kind::Product, Outcome::Created);

        $resumed = RunState::fromStored($state->toArray());

        self::assertNotNull($resumed);
        self::assertSame('100', $resumed->cursor);
        self::assertSame(['gid://ecwid/Product/1', 'gid://ecwid/Product/2'], array_keys($resumed->handled()));
        self::assertEquals($state, $resumed);
    }

    public function testTheNextPageAndTheRetiringStartWithNothingHandled(): void
    {
        $state = self::state();
        $state->markHandled('gid://ecwid/Product/1');
        $state->turnTo('100');
        self::assertSame([], $state->handled());

        $state->markHandled('gid://ecwid/Product/2');
        $state->finishReading();

        self::assertTrue($state->allRead);
        self::assertSame([], $state->handled());
        $state->advance();
        self::assertFalse($state->allRead);
    }

    public function testStepsThatKeepDyingAreCountedAcrossProcessesUntilOneSurvives(): void
    {
        $state = self::state();
        for ($step = 1; $step <= RunState::MAX_DEATHS; ++$step) {
            self::assertTrue($state->beginStep());
            $state = RunState::fromStored($state->toArray()) ?? self::fail('the state did not survive being stored');
        }
        self::assertFalse($state->beginStep());

        $state->survived();

        self::assertTrue($state->beginStep());
    }

    public function testAStateStoredByAnEarlierVersionIsReadAndAnUnreadableOneIsNoRun(): void
    {
        $stored = self::state()->toArray();
        unset($stored['handled'], $stored['all_read'], $stored['deaths']);

        self::assertEquals(self::state(), RunState::fromStored($stored));
        self::assertNull(RunState::fromStored([]));
        self::assertNull(RunState::fromStored([...$stored, 'mode' => 'unknown']));
    }

    public function testAFieldThatCannotBeReadDoesNotLoseTheRun(): void
    {
        $state = self::state();
        $state->turnTo('100');
        $stored = $state->toArray();

        foreach (['dry_run' => 'no', 'index' => '0', 'counts' => 'none', 'resume_at' => 'soon', 'pauses' => null, 'handled' => 'nothing', 'all_read' => 'no', 'deaths' => []] as $field => $broken) {
            self::assertEquals($state, RunState::fromStored([...$stored, $field => $broken]), $field);
        }
        self::assertEquals($state, RunState::fromStored([...$stored, 'kinds' => ['product', 7, 'nothing we know', 'order']]));
        self::assertNull(RunState::fromStored([...$stored, 'cursor' => 100])?->cursor);
    }

    private static function state(): RunState
    {
        return new RunState('run-1', Mode::Full, false, [Kind::Product, Kind::Order], '2026-12-26T01:00:00+00:00');
    }
}
