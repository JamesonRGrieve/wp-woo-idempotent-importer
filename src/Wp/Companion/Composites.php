<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\CompositeContract;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use IdempotentImporter\Wp\Writer\UnresolvedDependency;
use InvalidArgumentException;
use WC_Product;
use WooCompositeProducts\Component;
use WooCompositeProducts\Composite;
use WooCompositeProducts\Pricing;
use WooCompositeProducts\Wp\Composites as CompositesApi;

/**
 * Writes a product's `composite` (Mapping/CompositeContract) into the wp-woo-composite-products companion, on the product
 * object before the writer saves it, so an unchanged source still writes nothing. Every product on offer must already be
 * mirrored; until it is, the composite is deferred to the next run. A composite made in WordPress of a product whose source
 * has none is left alone: only what this wrote before is removed. Without the companion the composite is kept as
 * `_mirror_composite` meta and the run warns.
 */
final class Composites
{
    private const MIRROR_FIELD = '_mirror_composite';
    /** Marks a product whose composite came from its source. */
    private const WRITTEN_FIELD = '_mirror_composite_written';

    public function __construct(private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(CompositesApi::class);
    }

    /** @throws UnresolvedDependency when a product on offer isn't mirrored yet */
    public function apply(WC_Product $product, string $gid, ?Values $composite): void
    {
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $composite === null ? null : wp_json_encode($composite->all())]);
            if ($composite !== null) {
                $this->log->warning("{$gid}: lets its buyers choose its products; activate wp-woo-composite-products to offer the choice (kept as meta).");
            }

            return;
        }
        $written = $product->get_meta(self::WRITTEN_FIELD, true, 'edit') === '1';
        if ($composite === null && !$written) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => null]);

            return;
        }
        try {
            CompositesApi::apply($product, $composite === null ? null : new Composite(
                array_map(static fn(Values $component): Component => self::component($gid, $component), $composite->records('components')),
                $composite->string('pricing') === CompositeContract::FIXED ? Pricing::Fixed : Pricing::PerItem,
            ));
        } catch (InvalidArgumentException $e) {
            throw new SourceError("{$gid}: wp-woo-composite-products refused it: {$e->getMessage()}");
        }
        MetaSync::fields($meta, [self::MIRROR_FIELD => null, self::WRITTEN_FIELD => $composite === null ? null : '1']);
    }

    private static function component(string $gid, Values $component): Component
    {
        $default = $component->nullableString('default');
        $discount = $component->raw('discount');

        return new Component(
            $component->string('key'),
            $component->string('title'),
            array_map(static fn(string $sku): int => self::product($gid, $sku), $component->strings('skus')),
            $component->bool('optional'),
            $component->int('quantity'),
            default: $default === null ? null : self::product($gid, $default),
            discount: is_float($discount) || is_int($discount) ? (float) $discount : 0.0,
        );
    }

    private static function product(string $gid, string $sku): int
    {
        $id = $sku === '' ? 0 : wc_get_product_id_by_sku($sku);

        return $id > 0 ? $id : throw new UnresolvedDependency("{$gid}: its product with SKU \"{$sku}\" has not been mirrored yet.");
    }
}
