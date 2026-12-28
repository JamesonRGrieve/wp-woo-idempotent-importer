<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Support\Read;

/** Untrusted request input (already unslashed), read with a type and sanitised at the boundary. */
final readonly class Input
{
    /** @param array<array-key, mixed> $values */
    public function __construct(private array $values) {}

    public static function post(): self
    {
        return new self(self::unslashed($_POST));
    }

    public static function query(): self
    {
        return new self(self::unslashed($_GET));
    }

    public static function server(): self
    {
        return new self($_SERVER);
    }

    public function text(string $key): string
    {
        return sanitize_text_field(Read::scalar($this->values[$key] ?? null) ?? '');
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values[$key] ?? null;
        if (!is_numeric($value)) {
            return $default;
        }

        return absint($value);
    }

    public function has(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /** @return list<string> */
    public function keys(string $key): array
    {
        return array_values(array_map(static fn(mixed $item): string => sanitize_key(Read::scalar($item) ?? ''), Read::array($this->values[$key] ?? null)));
    }

    /** @return array<string, string> */
    public function textMap(string $key): array
    {
        $map = [];
        foreach (array_map(Read::scalar(...), Read::array($this->values[$key] ?? null)) as $name => $item) {
            if ($item !== null) {
                $map[sanitize_key((string) $name)] = sanitize_text_field($item);
            }
        }

        return $map;
    }

    /** The raw string (for values such as a request path that are normalised by their consumer). */
    public function raw(string $key): string
    {
        return Read::string($this->values[$key] ?? null) ?? '';
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return array<array-key, mixed>
     */
    private static function unslashed(array $values): array
    {
        return Read::array(wp_unslash($values));
    }
}
