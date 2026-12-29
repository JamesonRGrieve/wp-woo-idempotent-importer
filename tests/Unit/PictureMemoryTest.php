<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Wp\PictureMemory;
use PHPUnit\Framework\TestCase;

final class PictureMemoryTest extends TestCase
{
    private const MB = PictureMemory::MB;

    public function testAPhotoNeedsItsPixelsUnpackedNotItsFileSize(): void
    {
        $photo = PictureMemory::needed(4000, 3000, 'image/png', 4 * self::MB);

        // Measured with WordPress 7.2: such a photo took about 110 MB on top of what the import held.
        self::assertGreaterThan(110 * self::MB, $photo);
        self::assertLessThan(160 * self::MB, $photo);
        self::assertLessThan($photo, PictureMemory::needed(4000, 3000, 'image/jpeg', 4 * self::MB));
        self::assertLessThan(40 * self::MB, PictureMemory::needed(1200, 1200, 'image/png', self::MB));
    }

    public function testTheLimitStaysWhereThePictureFits(): void
    {
        self::assertSame(256 * self::MB, PictureMemory::limit(256 * self::MB, 100 * self::MB, 156 * self::MB));
        self::assertSame(-1, PictureMemory::limit(-1, 900 * self::MB, 900 * self::MB));
        self::assertSame(1024 * self::MB, PictureMemory::limit(1024 * self::MB, 200 * self::MB, 800 * self::MB));
    }

    public function testTheLimitIsRaisedByWhatIsMissingAndNoFurtherThanTheMost(): void
    {
        self::assertSame(320 * self::MB, PictureMemory::limit(256 * self::MB, 180 * self::MB, 140 * self::MB));
        self::assertSame(PictureMemory::MOST, PictureMemory::limit(256 * self::MB, 12 * self::MB, 500 * self::MB));
        self::assertNull(PictureMemory::limit(256 * self::MB, 13 * self::MB, 500 * self::MB));
    }
}
