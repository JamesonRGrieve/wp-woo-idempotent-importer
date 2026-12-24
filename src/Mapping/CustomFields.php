<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * A mapped object's custom fields (its typed metafields, and its named `custom_fields`) as fields an editor can show:
 * a field type of Secure Custom Fields and the value as that type stores it (Wp\CustomFieldValues writes them).
 *
 * @phpstan-type CustomField array{source: string, label: string, name: string, type: string, value: string|array<string, string>}
 */
final class CustomFields
{
    private const NAME_PREFIX = 'mf_';
    private const NAMED_SOURCE = 'custom_fields';
    private const LIST_PREFIX = 'list.';
    private const TYPES = [
        'multi_line_text_field' => 'textarea',
        'number_integer' => 'number',
        'number_decimal' => 'number',
        'boolean' => 'true_false',
        'date' => 'date_picker',
        'date_time' => 'date_time_picker',
        'url' => 'url',
        'color' => 'color_picker',
        'link' => 'link',
        'rating' => 'number',
        'rich_text_field' => 'wysiwyg',
        'single_line_text_field' => 'text',
        'id' => 'text',
        'money' => 'text',
        'dimension' => 'text',
        'volume' => 'text',
        'weight' => 'text',
        // Types from before metafield definitions.
        'string' => 'text',
        'integer' => 'number',
    ];

    /**
     * The fields with a type of their own. The rest (references to other objects, JSON) is only in the mirrored meta.
     *
     * @return list<CustomField>
     */
    public static function of(Values $fields): array
    {
        $result = [];
        foreach ($fields->metafields() as $source => $metafield) {
            $type = self::type($metafield['type']);
            $value = $type === null ? null : self::value($metafield['type'], $metafield['value']);
            if ($type !== null && $value !== null) {
                $dot = strpos($source, '.');
                $result[] = self::field($source, self::label($dot === false ? $source : substr($source, $dot + 1)), $type, $value);
            }
        }
        $named = [];
        foreach ($fields->records(self::NAMED_SOURCE) as $field) {
            $value = $field->string('value');
            if ($value !== '') {
                $named["#{$field->string('name')}"][] = $value;
            }
        }
        foreach ($named as $name => $values) {
            $name = substr($name, 1);
            $result[] = self::field(self::NAMED_SOURCE . '.' . $name, $name, 'textarea', implode("\n", $values));
        }

        return $result;
    }

    /**
     * @param string|array<string, string> $value
     *
     * @return CustomField
     */
    private static function field(string $source, string $label, string $type, string|array $value): array
    {
        return ['source' => $source, 'label' => $label, 'name' => self::name($source), 'type' => $type, 'value' => $value];
    }

    /** The field name a theme asks for: "custom.care" → "mf_custom_care"; told apart by a hash when letters are lost. */
    private static function name(string $source): string
    {
        $name = self::NAME_PREFIX . strtolower((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $source));

        return preg_match('/[^\x20-\x7E]/', $source) === 1 || strlen($name) > 150 ? substr($name, 0, 150) . '_' . substr(hash('sha256', $source), 0, 8) : $name;
    }

    private static function label(string $key): string
    {
        return ucfirst(trim(strtr($key, ['_' => ' ', '-' => ' '])));
    }

    private static function type(string $type): ?string
    {
        if (!str_starts_with($type, self::LIST_PREFIX)) {
            return self::TYPES[$type] ?? null;
        }

        return isset(self::TYPES[substr($type, strlen(self::LIST_PREFIX))]) ? 'textarea' : null;
    }

    /** @return string|array<string, string>|null null when the value isn't what its type promises */
    private static function value(string $type, string $value): string|array|null
    {
        if (str_starts_with($type, self::LIST_PREFIX)) {
            $items = json_decode($value, true);
            if (!is_array($items)) {
                return null;
            }
            $lines = array_map(self::text(...), array_values($items));

            return in_array(null, $lines, true) ? null : implode("\n", $lines);
        }
        if ($type === 'link') {
            $link = json_decode($value, true);
            $url = is_array($link) ? ($link['url'] ?? null) : null;
            $text = is_array($link) ? ($link['text'] ?? null) : null;

            return is_string($url) ? ['title' => is_string($text) ? $text : '', 'url' => $url, 'target' => ''] : null;
        }

        return match ($type) {
            'boolean' => $value === 'true' ? '1' : '0',
            'date' => self::date($value, 'Ymd'),
            'date_time' => self::date($value, DateTimeImmutable::ATOM),
            'money', 'dimension', 'volume', 'weight', 'rating' => self::text(json_decode($value, true)),
            'rich_text_field' => RichText::html(json_decode($value, true)),
            default => $value,
        };
    }

    /** One value in words: an amount with its currency, a measurement with its unit, a rating's number. */
    private static function text(mixed $value): ?string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (!is_array($value)) {
            return null;
        }
        $amount = $value['amount'] ?? $value['value'] ?? $value['url'] ?? null;
        $unit = $value['currency_code'] ?? $value['unit'] ?? null;

        return is_scalar($amount) ? trim((string) $amount . ' ' . (is_string($unit) ? $unit : '')) : null;
    }

    private static function date(string $value, string $format): ?string
    {
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format($format);
        } catch (Exception) {
            return null;
        }
    }
}
