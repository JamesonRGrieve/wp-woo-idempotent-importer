<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use IdempotentImporter\Mapping\CustomFields;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\Meta\MetaTarget;

/**
 * An object's custom fields in Secure Custom Fields, when it is active: one field group per kind of object, a field per
 * custom field, and each value with the reference that plugin finds its field by. A group or field that exists is the
 * shop's to rename and rearrange. The mirrored meta (Meta\MetaSync) is kept as it is.
 */
final class CustomFieldValues
{
    private const WRITTEN = '_mirror_custom_fields_written';
    private const REFERENCE_PREFIX = '_';

    private function __construct(private readonly string $param, private readonly string $value, private readonly string $title) {}

    public static function posts(string $postType, string $title): self
    {
        return new self('post_type', $postType, $title);
    }

    public static function terms(string $taxonomy, string $title): self
    {
        return new self('taxonomy', $taxonomy, $title);
    }

    public static function users(string $title): self
    {
        return new self('user_form', 'edit', $title);
    }

    /** Sets the object's fields, and removes those it had from an earlier import and has no more. */
    public function apply(MetaTarget $target, Values $fields): void
    {
        if (!function_exists('acf_update_field_group') || !function_exists('acf_update_field')) {
            return;
        }
        $previous = $target->get(self::WRITTEN);
        $previous = is_array($previous) ? array_filter($previous, is_string(...)) : [];
        $written = [];
        foreach (CustomFields::of($fields) as $field) {
            $key = $this->key('field', $field['source']);
            // A field of that name that isn't this one belongs to the shop.
            $reference = $target->get(self::REFERENCE_PREFIX . $field['name']);
            if ($reference !== $key && ($this->present($reference) || $this->present($target->get($field['name'])))) {
                continue;
            }
            $this->define($key, $field['name'], $field['label'], $field['type']);
            $target->set($field['name'], $field['type'] === 'date_time_picker' && is_string($field['value']) ? Dates::local($field['value']) : $field['value']);
            $target->set(self::REFERENCE_PREFIX . $field['name'], $key);
            $written[$key] = $field['name'];
        }
        foreach (array_diff_key($previous, $written) as $key => $name) {
            if ($target->get(self::REFERENCE_PREFIX . $name) === $key) {
                $target->delete($name);
                $target->delete(self::REFERENCE_PREFIX . $name);
            }
        }
        if ($written !== []) {
            $target->set(self::WRITTEN, $written);
        } elseif ($previous !== []) {
            $target->delete(self::WRITTEN);
        }
    }

    private function define(string $key, string $name, string $label, string $type): void
    {
        if (acf_get_field($key) !== false) {
            return;
        }
        $groupKey = $this->key('group', '');
        $group = acf_get_field_group($groupKey);
        if ($group === false) {
            $group = acf_update_field_group([
                'key' => $groupKey,
                'title' => $this->title,
                'location' => [[['param' => $this->param, 'operator' => '==', 'value' => $this->value]]],
            ]);
        }
        acf_update_field(['key' => $key, 'label' => $label, 'name' => $name, 'type' => $type, 'parent' => $group['ID']]);
    }

    private function key(string $prefix, string $source): string
    {
        return $prefix . '_' . substr(hash('sha256', "idempotent-importer|{$this->param}|{$this->value}|{$source}"), 0, 13);
    }

    private function present(mixed $value): bool
    {
        return $value !== '' && $value !== null && $value !== false;
    }
}
