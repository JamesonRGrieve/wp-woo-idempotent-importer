<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use WC_Product;
use WooCatalogMode\Flags;
use WooCatalogMode\Wp\CatalogMode as CatalogModeApi;

/**
 * Writes a product's or variant's `catalog` flags (Mapping/CatalogContract) into the wp-woo-catalog-mode
 * companion, on the product object before the writer saves it, so an unchanged source still writes nothing.
 * Without the companion the flags are kept as `_mirror_catalog` meta and the run warns that WooCommerce sells
 * what the source store didn't; they are applied once the companion is active and the product next changes.
 */
final class CatalogMode
{
    private const MIRROR_FIELD = 'catalog';

    public function __construct(private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(CatalogModeApi::class);
    }

    /** @param Values|null $catalog the mapped `catalog` field, null when the source sets no flag */
    public function apply(WC_Product $product, string $gid, ?Values $catalog): void
    {
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, ['_mirror_' . self::MIRROR_FIELD => $catalog === null ? null : wp_json_encode($catalog->all())]);
            if ($catalog !== null) {
                $this->log->warning("{$gid}: the source hides or won't sell this; activate wp-woo-catalog-mode to enforce it (kept as meta).");
            }

            return;
        }
        MetaSync::fields($meta, ['_mirror_' . self::MIRROR_FIELD => null]);
        CatalogModeApi::apply($product, $catalog === null ? Flags::none() : new Flags(
            $catalog->bool('price_hidden'),
            $catalog->nullableString('price_label'),
            $catalog->bool('purchasable'),
            $catalog->nullableString('purchase_message'),
            $catalog->bool('hidden'),
        ));
    }
}
