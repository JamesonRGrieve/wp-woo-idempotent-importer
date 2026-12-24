<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

// PHPStan stub of the wp-woo-product-options companion's public API (its README → PHP API), so the importer is analysed
// against the contract without the plugin installed. Keep it in step with the companion.

declare(strict_types=1);

namespace WooProductOptions {
    enum OptionType: string
    {
        case Text = 'text';
        case Textarea = 'textarea';
        case Choice = 'choice';
        case Checkboxes = 'checkboxes';
        case Date = 'date';
        case File = 'file';
    }

    enum PriceType: string
    {
        case Flat = 'flat';
        case Percent = 'percent';
        case PerCharacter = 'per_character';
    }

    final readonly class Choice
    {
        /** @throws \InvalidArgumentException */
        public function __construct(public string $label, public float $price = 0.0, public PriceType $priceType = PriceType::Flat) {}
    }

    final readonly class Option
    {
        /**
         * @param list<Choice> $choices
         *
         * @throws \InvalidArgumentException
         */
        public function __construct(
            public string $key,
            public string $label,
            public OptionType $type,
            public bool $required = false,
            public array $choices = [],
            public float $price = 0.0,
            public PriceType $priceType = PriceType::Flat,
            public ?int $maxLength = null,
        ) {}
    }

    final readonly class Options
    {
        /**
         * @param list<Option> $options
         *
         * @throws \InvalidArgumentException
         */
        public function __construct(public array $options) {}
    }
}

namespace WooProductOptions\Wp {
    use WC_Product;
    use WooProductOptions\Options;

    final class ProductOptions
    {
        public static function get(WC_Product $product): ?Options
        {
            return null;
        }

        public static function apply(WC_Product $product, ?Options $options): bool
        {
            return false;
        }
    }
}
