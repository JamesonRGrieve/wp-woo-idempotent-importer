<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

/**
 * The time of the step that is running. A step ends between two objects, but the pictures of one object alone can take
 * longer than PHP allows (a photo of 12 megapixels takes seconds), so the time is also looked at before each new picture.
 * The pictures that were added stay, and a step always adds one, so an object with many is done after a few steps.
 */
final class StepTime
{
    private ?float $deadline = null;
    private int $added = 0;

    public function begin(float $deadline): void
    {
        $this->deadline = $deadline;
        $this->added = 0;
    }

    /** Outside a step (an object synced by itself) there is no deadline. */
    public function end(): void
    {
        $this->deadline = null;
    }

    public function pictureAdded(): void
    {
        ++$this->added;
    }

    /** @throws OutOfTime */
    public function beforePicture(float $now): void
    {
        if ($this->deadline !== null && $now >= $this->deadline && $this->added > 0) {
            throw new OutOfTime('No time is left for another picture.');
        }
    }
}
