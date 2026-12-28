<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

use IdempotentImporter\Support\Read;
use IdempotentImporter\Wp\Options;

/**
 * One run at a time. add_option is atomic (the option name is unique), so only one caller can take a
 * free lock; a lock whose holder stopped refreshing it expires.
 */
final class RunLock
{
    public const OPTION = 'iim_run_lock';
    public const TTL_SECONDS = 600;

    public function acquire(string $runId): bool
    {
        $lock = ['run' => $runId, 'expires' => time() + self::TTL_SECONDS];
        if (add_option(self::OPTION, $lock, '', false)) {
            return true;
        }
        $expires = Read::whole(Options::array(self::OPTION)['expires'] ?? null);
        if ($expires !== null && $expires < time()) {
            update_option(self::OPTION, $lock, false);

            return true;
        }

        return false;
    }

    public function refresh(string $runId): void
    {
        $this->holdUntil($runId, time());
    }

    /** Keeps the lock through a pause: it expires TTL_SECONDS after $until, when the paused run resumes. */
    public function holdUntil(string $runId, int $until): void
    {
        if ($this->holder() === $runId) {
            update_option(self::OPTION, ['run' => $runId, 'expires' => $until + self::TTL_SECONDS], false);
        }
    }

    public function release(string $runId): void
    {
        if ($this->holder() === $runId) {
            delete_option(self::OPTION);
        }
    }

    /** @phpstan-impure */
    public function holder(): ?string
    {
        $current = Options::array(self::OPTION);
        $expires = Read::whole($current['expires'] ?? null);

        return $expires === null || $expires < time() ? null : Read::string($current['run'] ?? null);
    }
}
