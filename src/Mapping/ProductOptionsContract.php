<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

use IdempotentImporter\Support\Decimal;

/**
 * The `product_options` field of a mapped product: what the buyer fills in or chooses that makes no variation, and what
 * that adds to the price. The wp-woo-product-options companion shows and prices it. Null when the product has none.
 *
 * The types are the companion's: text, textarea, choice (one), checkboxes (any number), date and file. An option it can't
 * hold exactly is left out with a warning; its source data stays in the product's meta.
 */
final class ProductOptionsContract
{
    public const TEXT = 'text';
    public const TEXTAREA = 'textarea';
    public const CHOICE = 'choice';
    public const CHECKBOXES = 'checkboxes';
    public const DATE = 'date';
    public const FILE = 'file';

    public const FLAT = 'flat';
    public const PERCENT = 'percent';

    private const KEY_LENGTH = 50;

    /** @return array{label: string, price: string, price_type: string} */
    public static function choice(string $label, string $price = '0', string $priceType = self::FLAT): array
    {
        return ['label' => trim($label), 'price' => Decimal::normalise($price), 'price_type' => $priceType];
    }

    /**
     * @param string $id what tells the option apart at its source, best an id that stays when its label changes
     * @param list<array{label: string, price: string, price_type: string}> $choices for choice and checkboxes
     * @param string $price for the other types, added when the buyer fills it in
     *
     * @return array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}
     */
    public static function option(string $id, string $label, string $type, bool $required, array $choices = [], string $price = '0', string $priceType = self::FLAT, ?int $maxLength = null): array
    {
        return [
            'key' => self::key($id),
            'label' => trim($label),
            'type' => $type,
            'required' => $required,
            'choices' => $choices,
            'price' => Decimal::normalise($price),
            'price_type' => $priceType,
            'max_length' => $maxLength !== null && $maxLength > 0 ? $maxLength : null,
        ];
    }

    /**
     * The options the companion can hold, and a warning for each it can't.
     *
     * @param list<array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}> $options
     * @param list<string> $unknown the labels of options of a type the companion doesn't have
     *
     * @return array{0: list<array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int}>|null, 1: list<string>}
     */
    public static function fit(string $title, array $options, array $unknown = []): array
    {
        $kept = [];
        $warnings = array_map(static fn(string $label): string => self::warning($title, $label, 'has a type wp-woo-product-options has no field for'), $unknown);
        foreach ($options as $option) {
            $problem = self::problem($option);
            if ($problem !== null) {
                $warnings[] = self::warning($title, $option['label'], $problem);
            } elseif (in_array($option['key'], array_column($kept, 'key'), true)) {
                $warnings[] = self::warning($title, $option['label'], 'has the same id as another one');
            } else {
                $kept[] = $option;
            }
        }

        return [$kept === [] ? null : $kept, $warnings];
    }

    /** @param array{key: string, label: string, type: string, required: bool, choices: list<array{label: string, price: string, price_type: string}>, price: string, price_type: string, max_length: ?int} $option */
    private static function problem(array $option): ?string
    {
        $labels = array_column($option['choices'], 'label');

        return match (true) {
            $option['label'] === '' => 'has no name',
            in_array($option['type'], [self::CHOICE, self::CHECKBOXES], true) && $labels === [] => 'has no choices',
            in_array('', $labels, true) => 'has a choice without a name',
            count(array_unique($labels)) !== count($labels) => 'has two choices with the same name',
            default => null,
        };
    }

    private static function warning(string $title, string $label, string $problem): string
    {
        return "\"{$title}\": its option \"{$label}\" {$problem}, so buyers aren't asked for it (it is meta).";
    }

    /** The id as the companion's keys are written; one with other characters, or too long, keeps apart by its hash. */
    private static function key(string $id): string
    {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($id)), '-');

        return $key === strtolower($id) && strlen($key) <= self::KEY_LENGTH && $key !== '' ? $key : trim(substr($key, 0, self::KEY_LENGTH), '-') . '-' . substr(md5($id), 0, 8);
    }
}
