<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Support\Read;

/** Typed reads of WordPress options (get_option returns whatever was stored). */
final class Options
{
    public static function int(string $name, int $default = 0): int
    {
        $value = get_option($name, $default);
        if (!is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }

    public static function string(string $name, string $default = ''): string
    {
        return Read::string(get_option($name, $default)) ?? $default;
    }

    /** @return array<array-key, mixed> */
    public static function array(string $name): array
    {
        return Read::array(get_option($name, []));
    }
}
