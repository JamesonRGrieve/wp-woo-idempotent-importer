<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Support;

/** Values whose type nobody promises (decoded JSON, stored options and meta), read with a type: one of another type counts as absent. */
final class Read
{
    public static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    public static function scalar(mixed $value): ?string
    {
        return is_scalar($value) ? (string) $value : null;
    }

    /** A string with something in it. */
    public static function filled(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** A string with something in it, or a number as a plain decimal. */
    public static function text(mixed $value): ?string
    {
        return is_int($value) || is_float($value) ? Decimal::of($value) : self::filled($value);
    }

    /** Text, or a number or true or false as they are written. */
    public static function spelled(mixed $value): ?string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : self::text($value);
    }

    public static function bool(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    /** An integer that is one already. */
    public static function whole(mixed $value): ?int
    {
        return is_int($value) ? $value : null;
    }

    /** A whole number, from a number or its text; 0 for anything else. */
    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** A number, or one written as text. */
    public static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @return array<array-key, mixed> */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return array<array-key, string> the strings among an array's values, under their own keys */
    public static function strings(mixed $value): array
    {
        return array_filter(self::array($value), static fn(mixed $item): bool => is_string($item));
    }

    /** @return list<array<array-key, mixed>> the arrays among an array's values */
    public static function arrays(mixed $value): array
    {
        return array_values(array_filter(self::array($value), static fn(mixed $item): bool => is_array($item)));
    }
}
