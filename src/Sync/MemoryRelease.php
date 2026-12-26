<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

use Closure;

/**
 * WordPress keeps every object it loads in memory until the process ends, so a run in one process (the CLI's) would
 * grow with the size of the shop. This calls for that cache to be emptied each time a number of objects was handled.
 */
final class MemoryRelease
{
    public const OBJECTS = 100;

    private int $handled = 0;

    /** @param Closure(): mixed $release */
    public function __construct(private readonly Closure $release) {}

    public function afterObject(): void
    {
        if (++$this->handled % self::OBJECTS === 0) {
            ($this->release)();
        }
    }
}
