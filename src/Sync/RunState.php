<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Sync;

use IdempotentImporter\Model\Kind;

/** A run in progress, persisted between steps so a run survives across scheduler actions. */
final class RunState
{
    public const OPTION = 'iim_run_state';
    /** Steps that may die in a row without finishing anything before the kind is given up as failed. */
    public const MAX_DEATHS = 5;

    /**
     * @param list<Kind> $kinds
     * @param array<string, true> $handled the objects of the page at $cursor (or, once all is read, of the retiring) already handled
     * @param bool $allRead whether every page of the current kind was read, so that only the retiring is left
     * @param int $deaths steps in a row that began and never came to save anything
     */
    public function __construct(
        public readonly string $id,
        public readonly Mode $mode,
        public readonly bool $dryRun,
        public readonly array $kinds,
        public readonly string $startedAt,
        public int $index = 0,
        public ?string $cursor = null,
        public RunCounts $counts = new RunCounts(),
        public ?int $resumeAt = null,
        public int $pauses = 0,
        private array $handled = [],
        public bool $allRead = false,
        private int $deaths = 0,
    ) {}

    /** Whether the run is pausing for its source (see PausePolicy) at Unix time $now. */
    public function isPaused(int $now): bool
    {
        return $this->resumeAt !== null && $this->resumeAt > $now;
    }

    public function current(): ?Kind
    {
        return $this->kinds[$this->index] ?? null;
    }

    public function advance(): void
    {
        ++$this->index;
        $this->turnTo(null);
        $this->allRead = false;
    }

    /** Goes on to the page at $cursor, of which nothing is handled yet. */
    public function turnTo(?string $cursor): void
    {
        $this->cursor = $cursor;
        $this->handled = [];
    }

    /** The current kind has no more pages. */
    public function finishReading(): void
    {
        $this->allRead = true;
        $this->turnTo(null);
    }

    public function markHandled(string $gid): void
    {
        $this->handled[$gid] = true;
    }

    /** @return array<string, true> what earlier steps, out of time in the middle of this page, already handled */
    public function handled(): array
    {
        return $this->handled;
    }

    /**
     * Counts a step as dead until it proves otherwise (survived); PHP's time or memory limit ends a process without
     * a word. Returns false when too many died in a row.
     */
    public function beginStep(): bool
    {
        return ++$this->deaths <= self::MAX_DEATHS;
    }

    public function survived(): void
    {
        $this->deaths = 0;
    }

    /** @phpstan-impure the run in progress, as last saved */
    public static function load(): ?self
    {
        return self::fromStored(get_option(self::OPTION));
    }

    public static function fromStored(mixed $stored): ?self
    {
        if (!is_array($stored) || !is_string($stored['id'] ?? null)) {
            return null;
        }
        $mode = Mode::tryFrom(is_string($stored['mode'] ?? null) ? $stored['mode'] : '');
        $kinds = [];
        foreach (is_array($stored['kinds'] ?? null) ? $stored['kinds'] : [] as $kind) {
            $parsed = is_string($kind) ? Kind::tryFrom($kind) : null;
            if ($parsed !== null) {
                $kinds[] = $parsed;
            }
        }
        if ($mode === null || !is_string($stored['started_at'] ?? null)) {
            return null;
        }

        return new self(
            $stored['id'],
            $mode,
            ($stored['dry_run'] ?? false) === true,
            $kinds,
            $stored['started_at'],
            is_int($stored['index'] ?? null) ? $stored['index'] : 0,
            is_string($stored['cursor'] ?? null) ? $stored['cursor'] : null,
            RunCounts::fromArray(is_array($stored['counts'] ?? null) ? $stored['counts'] : []),
            is_int($stored['resume_at'] ?? null) ? $stored['resume_at'] : null,
            is_int($stored['pauses'] ?? null) ? $stored['pauses'] : 0,
            array_fill_keys(array_filter(is_array($stored['handled'] ?? null) ? $stored['handled'] : [], is_string(...)), true),
            ($stored['all_read'] ?? false) === true,
            is_int($stored['deaths'] ?? null) ? $stored['deaths'] : 0,
        );
    }

    public function save(): void
    {
        update_option(self::OPTION, $this->toArray(), false);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'mode' => $this->mode->value,
            'dry_run' => $this->dryRun,
            'kinds' => array_map(static fn(Kind $kind): string => $kind->value, $this->kinds),
            'started_at' => $this->startedAt,
            'index' => $this->index,
            'cursor' => $this->cursor,
            'counts' => $this->counts->toArray(),
            'resume_at' => $this->resumeAt,
            'pauses' => $this->pauses,
            'handled' => array_keys($this->handled),
            'all_read' => $this->allRead,
            'deaths' => $this->deaths,
        ];
    }

    public static function clear(): void
    {
        delete_option(self::OPTION);
    }
}
