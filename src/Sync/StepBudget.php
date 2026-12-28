<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

/** How long a step of a run may work, so that PHP's time limit doesn't end it. */
final class StepBudget
{
    public const SECONDS = 20.0;
    /** The part of PHP's limit to use: the rest is for the object being written when the time is up. */
    private const SHARE = 0.75;

    /** The seconds since the process began its request; 0 when it doesn't say when that was. */
    public static function used(mixed $started, float $now): float
    {
        return is_float($started) ? max(0.0, $now - $started) : 0.0;
    }

    /**
     * @param int $limit PHP's limit in seconds, 0 for none
     * @param float $used seconds of it that this process used before the step, for another step for example
     * @return float 0 when too little is left to begin
     */
    public static function of(int $limit, float $used): float
    {
        return $limit <= 0 ? self::SECONDS : min(self::SECONDS, max(0.0, (float) $limit * self::SHARE - $used));
    }
}
