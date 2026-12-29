<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use Closure;

/**
 * The memory WordPress needs to make a picture's smaller sizes with GD, which unpacks the whole picture inside PHP's
 * limit. Running out there ends the process, and with it the import, so it is worked out before the picture is opened.
 */
final class PictureMemory
{
    /** The limit is raised to this at most: a photo that needs more is kept as it came. */
    public const MOST = 512 * self::MB;
    public const MB = 1024 * 1024;
    private const UNLIMITED = -1;
    /** What GD holds for a pixel, and what a decoder that unpacks the picture first (any but JPEG's) holds as well. */
    private const PIXEL = 4;
    /** WordPress keeps a copy of a big photo, at most this long and wide, while it makes the smaller ones. */
    private const SCALED = 2560;
    /** For the smaller sizes themselves and what other plugins do with a new picture. */
    private const SPARE = 16 * self::MB;

    /** The limit before it was raised, while it is. */
    private ?int $before = null;

    /**
     * @param Closure(): int $allowed PHP's limit
     * @param Closure(): int $used what PHP holds now
     * @param Closure(int): mixed $raise asks for a higher limit; the site or its host may refuse
     * @param Closure(int): mixed $restore
     */
    public function __construct(
        private readonly Closure $allowed,
        private readonly Closure $used,
        private readonly Closure $raise,
        private readonly Closure $restore,
    ) {}

    /** Whether that much more fits, under a raised limit if need be. Afterwards release() sets the limit back. */
    public function reserve(int $needed): bool
    {
        $before = ($this->allowed)();
        $limit = self::limit($before, ($this->used)(), $needed);
        if ($limit === null || $limit === $before) {
            return $limit !== null;
        }
        $this->before = $before;
        ($this->raise)($limit);

        return ($this->allowed)() >= $limit;
    }

    /** Back to the site's own limit, unless more than that is in use still: PHP would refuse it. */
    public function release(): void
    {
        if ($this->before !== null && ($this->used)() < $this->before) {
            ($this->restore)($this->before);
        }
        $this->before = null;
    }

    public static function needed(int $width, int $height, string $mime, int $fileBytes): int
    {
        $unpacked = $width * $height * self::PIXEL;
        $scaled = min($width, self::SCALED) * min($height, self::SCALED) * self::PIXEL;

        return $fileBytes + $unpacked * ($mime === 'image/jpeg' ? 1 : 2) + $scaled + self::SPARE;
    }

    /** The limit under which that much more fits: the one there is, a higher one, or null when that would be too high. */
    public static function limit(int $limit, int $used, int $needed): ?int
    {
        if ($limit === self::UNLIMITED || $used + $needed <= $limit) {
            return $limit;
        }

        return $used + $needed <= self::MOST ? $used + $needed : null;
    }
}
