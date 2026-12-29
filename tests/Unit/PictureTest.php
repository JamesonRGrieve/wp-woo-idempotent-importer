<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Tests\Support\Picture;
use PHPUnit\Framework\TestCase;

/** The pictures of the generated store: they must weigh on WordPress as a real shop's do. */
final class PictureTest extends TestCase
{
    public function testOneInEightIsAPhoto(): void
    {
        $sizes = array_map(static fn(int $number): string => implode('x', Picture::size("/picture-{$number}.png")), range(1, 800));
        $counts = array_count_values($sizes);

        ksort($counts);

        self::assertSame(['1200x1200', '4000x3000'], array_keys($counts));
        self::assertEqualsWithDelta(100, $counts['4000x3000'], 40);
    }

    public function testEachIsARealPictureOfItsOwn(): void
    {
        $photo = self::named([4000, 3000]);
        $web = self::named([1200, 1200]);

        foreach ([[$photo, 4000, 3000, 3_000_000], [$web, 1200, 1200, 400_000]] as [$name, $width, $height, $bytes]) {
            $picture = Picture::png($name);
            $read = getimagesizefromstring($picture);

            self::assertSame([$width, $height, 'image/png'], $read === false ? [] : [$read[0], $read[1], $read['mime']]);
            self::assertGreaterThan($bytes, strlen($picture));
            self::assertSame(md5($picture), md5(Picture::png($name)));
        }
        self::assertNotSame(md5(Picture::png($web)), md5(Picture::png('another ' . $web)));
    }

    /** @param array{int, int} $size */
    private static function named(array $size): string
    {
        for ($number = 1; Picture::size("/picture-{$number}.png") !== $size; ++$number);

        return "/picture-{$number}.png";
    }
}
