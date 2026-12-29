<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\SquareOnline\Mapping;

use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Source\SourceError;

/**
 * A Square time period → times of the week (Mapping/DiscountRuleContract). Square keeps one as an iCalendar event of
 * SUMMARY, DTSTART (local time), DURATION and RRULE. Those repeated every week, on the days BYDAY names (else on
 * DTSTART's), or every day are mirrored; a single period, another repetition, and one that ends are Unsupported.
 */
final readonly class TimePeriod
{
    /** iCalendar's days, Monday first. */
    private const DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];
    private const MINUTES_A_DAY = 1440;
    private const MINUTES_A_WEEK = 10080;
    private const SECONDS_A_MINUTE = 60;

    /**
     * @param string $firstDay the day it starts to repeat, Y-m-d
     * @param list<array{day: int, start: int, minutes: int}> $times
     */
    private function __construct(
        public string $firstDay,
        public array $times,
    ) {}

    public static function read(string $rule, string $event): self
    {
        $fields = [];
        foreach (preg_split('/\R/', str_replace(["\r\n ", "\n "], '', $event)) ?: [] as $line) {
            [$name, $value] = array_pad(explode(':', trim($line), 2), 2, '');
            $fields[strtoupper($name)] = $value;
        }
        $start = $fields['DTSTART'] ?? '';
        if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})$/', $start, $at) !== 1) {
            throw new SourceError("\"{$rule}\" has a time period that starts at \"{$start}\", which isn't a local date and time.");
        }
        $firstDay = "{$at[1]}-{$at[2]}-{$at[3]}";
        $minutes = self::minutes($rule, $fields['DURATION'] ?? '');
        $times = [];
        foreach (self::days($rule, $fields['RRULE'] ?? '', $firstDay) as $day) {
            // A time of the week lasts at most a day: a longer one goes on as the next day's.
            $first = (int) $at[4] * self::SECONDS_A_MINUTE + (int) $at[5];
            for ($left = $minutes; $left > 0; $left -= self::MINUTES_A_DAY, $day = $day % count(self::DAYS) + 1) {
                $times[] = DiscountRuleContract::time($day, $first, min($left, self::MINUTES_A_DAY));
            }
        }

        return new self($firstDay, $times);
    }

    /** @return list<int> the days it is on, 1 (Monday) to 7 (Sunday) */
    private static function days(string $rule, string $repeat, string $firstDay): array
    {
        if ($repeat === '') {
            throw new Unsupported("\"{$rule}\" is for a time period that doesn't repeat; discount rules have times of the week.");
        }
        $parts = [];
        foreach (explode(';', strtoupper($repeat)) as $part) {
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[$name] = $value;
        }
        $frequency = $parts['FREQ'] ?? '';
        $by = $parts['BYDAY'] ?? '';
        $interval = $parts['INTERVAL'] ?? '1';
        unset($parts['FREQ'], $parts['BYDAY'], $parts['INTERVAL'], $parts['WKST']);
        if (!in_array($frequency, ['WEEKLY', 'DAILY'], true) || $interval !== '1' || $parts !== []) {
            throw new Unsupported("\"{$rule}\" is for a time period repeated as {$repeat}; discount rules have times of the week.");
        }
        if ($by === '') {
            return $frequency === 'DAILY' ? range(1, count(self::DAYS)) : [(int) date('N', (int) strtotime("{$firstDay} UTC"))];
        }
        $days = [];
        foreach (explode(',', $by) as $name) {
            $day = array_search($name, self::DAYS, true);
            if ($day === false) {
                throw new SourceError("\"{$rule}\" has a time period on \"{$name}\", which isn't a day of the week.");
            }
            $days[] = $day + 1;
        }

        return $days;
    }

    /** An iCalendar duration in minutes, its seconds rounded up. Square's own example leaves out the T (P2H). */
    private static function minutes(string $rule, string $duration): int
    {
        if (preg_match('/^P(?:(\d+)W)?(?:(\d+)D)?T?(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?$/', strtoupper($duration), $match) !== 1) {
            throw new SourceError("\"{$rule}\" has a time period that lasts \"{$duration}\", which isn't a duration.");
        }
        $part = static fn(int $index): int => (int) ($match[$index] ?? 0);
        $minutes = $part(1) * self::MINUTES_A_WEEK + $part(2) * self::MINUTES_A_DAY + $part(3) * self::SECONDS_A_MINUTE + $part(4) + intdiv($part(5) + self::SECONDS_A_MINUTE - 1, self::SECONDS_A_MINUTE);
        if ($minutes < 1 || $minutes > self::MINUTES_A_WEEK) {
            throw new Unsupported("\"{$rule}\" has a time period that lasts \"{$duration}\"; a time of the week lasts up to a week.");
        }

        return $minutes;
    }
}
