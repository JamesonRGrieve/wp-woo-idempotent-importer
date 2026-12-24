<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use InvalidArgumentException;
use WC_Product;
use WooProductOptions\Choice;
use WooProductOptions\Option;
use WooProductOptions\Options;
use WooProductOptions\OptionType;
use WooProductOptions\PriceType;
use WooProductOptions\Wp\ProductOptions as ProductOptionsApi;

/**
 * Writes a product's `product_options` (Mapping/ProductOptionsContract) into the wp-woo-product-options companion, on the
 * product object before the writer saves it, so an unchanged source still writes nothing. Options that were added in
 * WordPress to a product whose source has none are left alone: only what this wrote before is removed. Without the
 * companion the options are kept as `_mirror_product_options` meta and the run warns.
 */
final class ProductOptions
{
    private const MIRROR_FIELD = '_mirror_product_options';
    /** Marks a product whose options came from its source. */
    private const WRITTEN_FIELD = '_mirror_product_options_written';

    public function __construct(private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(ProductOptionsApi::class);
    }

    /** @param list<Values> $options none when the source has none */
    public function apply(WC_Product $product, string $gid, array $options): void
    {
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $options === [] ? null : wp_json_encode(array_map(static fn(Values $option): array => $option->all(), $options))]);
            if ($options !== []) {
                $this->log->warning("{$gid}: asks its buyers for options; activate wp-woo-product-options to ask for them (kept as meta).");
            }

            return;
        }
        $written = $product->get_meta(self::WRITTEN_FIELD, true, 'edit') === '1';
        MetaSync::fields($meta, [self::MIRROR_FIELD => null, self::WRITTEN_FIELD => $options === [] ? null : '1']);
        if ($options === [] && !$written) {
            return;
        }
        try {
            ProductOptionsApi::apply($product, $options === [] ? null : new Options(array_map(self::option(...), $options)));
        } catch (InvalidArgumentException $e) {
            throw new SourceError("{$gid}: wp-woo-product-options refused its options: {$e->getMessage()}");
        }
    }

    private static function option(Values $option): Option
    {
        return new Option(
            $option->string('key'),
            $option->string('label'),
            OptionType::from($option->string('type')),
            $option->bool('required'),
            array_map(static fn(Values $choice): Choice => new Choice($choice->string('label'), (float) $choice->string('price'), PriceType::from($choice->string('price_type'))), $option->records('choices')),
            (float) $option->string('price'),
            PriceType::from($option->string('price_type')),
            $option->nullableInt('max_length'),
        );
    }
}
