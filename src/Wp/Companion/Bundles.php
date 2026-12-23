<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\BundleContract;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use IdempotentImporter\Wp\Writer\Targets;
use IdempotentImporter\Wp\Writer\UnresolvedDependency;
use WC_Product;
use WooBundles\Bundle;
use WooBundles\Item;
use WooBundles\Pricing;
use WooBundles\Wp\Bundles as BundlesApi;

/**
 * Writes a product's `bundle` (Mapping/BundleContract) into the wp-woo-bundles companion, on the product object
 * before the writer saves it, so an unchanged source still writes nothing. Each component must already be
 * mirrored (by its variant's gid, or its SKU); until it is, the bundle is deferred to the next run. Without the
 * companion the bundle is kept as `_mirror_bundle` meta and the run warns.
 */
final class Bundles
{
    private const MIRROR_FIELD = '_mirror_bundle';

    public function __construct(private readonly Targets $targets, private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(BundlesApi::class);
    }

    /** @throws UnresolvedDependency when a component isn't mirrored yet */
    public function apply(WC_Product $product, string $gid, ?Values $bundle): void
    {
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $bundle === null ? null : wp_json_encode($bundle->all())]);
            if ($bundle !== null) {
                $this->log->warning("{$gid}: a bundle at its source; activate wp-woo-bundles to sell it as one (kept as meta).");
            }

            return;
        }
        if ($bundle === null) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => null]);
            BundlesApi::apply($product, null);

            return;
        }
        $items = array_map(fn(Values $item): Item => new Item(
            $this->component($gid, $item),
            $item->int('quantity'),
            $item->bool('optional'),
        ), $bundle->records('items'));
        MetaSync::fields($meta, [self::MIRROR_FIELD => null]);
        $sum = $bundle->string('pricing') === BundleContract::SUM;
        $discount = $bundle->raw('discount');
        BundlesApi::apply($product, new Bundle(
            $items,
            $sum ? Pricing::Sum : Pricing::Fixed,
            $sum && (is_float($discount) || is_int($discount)) ? (float) $discount : 0.0,
        ));
    }

    private function component(string $gid, Values $item): int
    {
        $variant = $item->nullableString('variant_gid');
        if ($variant !== null) {
            return $this->targets->require(Kind::Variant, $variant);
        }
        $sku = $item->nullableString('sku') ?? '';
        $id = $sku === '' ? 0 : wc_get_product_id_by_sku($sku);

        return $id > 0 ? $id : throw new UnresolvedDependency("{$gid}: its bundle item with SKU \"{$sku}\" has not been mirrored yet.");
    }
}
