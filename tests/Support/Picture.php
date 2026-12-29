<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;
use RuntimeException;

/**
 * A PNG as large as the pictures of a real shop, in pixels and in bytes: what WordPress needs to make its smaller sizes
 * goes by the pixels. The same name always gives the same picture, and another name another one.
 */
final class Picture
{
    /** A phone's photo as it was uploaded (12 megapixels), one picture in this many. The rest are ready for the web. */
    private const PHOTO_EVERY = 8;
    private const PHOTO = [4000, 3000];
    private const WEB = [1200, 1200];
    /** One line in this many is noise, which doesn't compress: that gives the photo about 4 MB. */
    private const NOISE_EVERY = 8;
    private const COLOURS = 3;
    private const DEPTH = 8;
    private const TRUE_COLOUR = 2;

    /** @return array{positive-int, positive-int} its width and height */
    public static function size(string $name): array
    {
        return crc32($name) % self::PHOTO_EVERY === 0 ? self::PHOTO : self::WEB;
    }

    public static function png(string $name): string
    {
        [$width, $height] = self::size($name);
        $random = new Randomizer(new Xoshiro256StarStar(crc32($name)));
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 1]);
        if ($deflate === false) {
            throw new RuntimeException('zlib does not compress.');
        }
        $plain = str_repeat($random->getBytes(self::COLOURS), $width);
        $lines = '';
        for ($line = 0; $line < $height; ++$line) {
            // Each line begins with its filter: 0, none.
            $lines .= deflate_add($deflate, "\0" . ($line % self::NOISE_EVERY === 0 ? $random->getBytes($width * self::COLOURS) : $plain), ZLIB_NO_FLUSH);
        }
        $lines .= deflate_add($deflate, '', ZLIB_FINISH);

        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $width, $height, self::DEPTH, self::TRUE_COLOUR, 0, 0, 0))
            . self::chunk('IDAT', $lines)
            . self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }
}
