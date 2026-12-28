<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Meta;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Support\Read;

/**
 * Writes the importer's meta onto any WordPress object: the Shopify identity, mapped scalar fields, and
 * Shopify metafields (one meta key each, with their types alongside). Metafields removed in Shopify are
 * removed here too; meta the importer never wrote is never touched.
 */
final class MetaSync
{
    public const GID = '_mirror_gid';
    public const DELETED = '_mirror_deleted';
    public const METAFIELD_PREFIX = '_mirror_mf_';
    public const METAFIELD_KEYS = '_mirror_mf_keys';
    public const METAFIELD_TYPES = '_mirror_mf_types';
    public const FIELD_PREFIX = '_mirror_';
    public const METAFIELDS_FIELD = 'meta';

    /**
     * The Shopify identity, the metafields, and every mapped field the writer did not consume into a
     * native WordPress field, as `_mirror_<field>` meta. Nothing mapped is ever silently dropped.
     *
     * @param list<string> $consumed fields the writer stored natively
     */
    public static function mirror(MetaTarget $target, string $gid, Values $fields, array $consumed): void
    {
        self::fields($target, [self::GID => $gid, self::DELETED => null]);
        $mirrored = array_diff_key($fields->all(), array_flip([self::METAFIELDS_FIELD, ...$consumed]));
        foreach (array_keys($mirrored) as $field) {
            self::field($target, self::FIELD_PREFIX . $field, $mirrored[$field] === [] ? null : $mirrored[$field]);
        }
        self::metafields($target, $fields->metafields());
    }

    /**
     * Sets each value; a null value deletes the key.
     *
     * @param array<string, mixed> $values meta key => value
     */
    public static function fields(MetaTarget $target, array $values): void
    {
        foreach (array_keys($values) as $key) {
            self::field($target, $key, $values[$key]);
        }
    }

    /**
     * Meta is stored as strings or arrays: scalars become strings (booleans "1"/"0").
     *
     * @return string|array<array-key, mixed>
     */
    private static function storable(mixed $value): string|array
    {
        return match (true) {
            is_array($value), is_string($value) => $value,
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_float($value) => (string) $value,
            default => (string) wp_json_encode($value),
        };
    }

    /** @param array<string, array{type: string, value: string}> $metafields "<namespace>.<key>" => typed value */
    public static function metafields(MetaTarget $target, array $metafields): void
    {
        $previous = Read::strings($target->get(self::METAFIELD_KEYS));
        foreach (array_diff($previous, array_keys($metafields)) as $removed) {
            $target->delete(self::METAFIELD_PREFIX . $removed);
        }
        $types = [];
        foreach ($metafields as $name => $metafield) {
            $target->set(self::METAFIELD_PREFIX . $name, $metafield['value']);
            $types[$name] = $metafield['type'];
        }
        self::fields($target, [
            self::METAFIELD_KEYS => $metafields === [] ? null : array_keys($metafields),
            self::METAFIELD_TYPES => $types === [] ? null : $types,
        ]);
    }

    /**
     * The metafields mirrored onto an object, as "<namespace>.<key>" => value.
     *
     * @return array<string, string>
     */
    public static function readMetafields(MetaTarget $target): array
    {
        $metafields = [];
        foreach (Read::strings($target->get(self::METAFIELD_KEYS)) as $name) {
            $value = Read::scalar($target->get(self::METAFIELD_PREFIX . $name));
            if ($value !== null) {
                $metafields[$name] = $value;
            }
        }

        return $metafields;
    }

    private static function field(MetaTarget $target, string $key, mixed $value): void
    {
        if ($value === null) {
            $target->delete($key);
        } else {
            $target->set($key, self::storable($value));
        }
    }
}
