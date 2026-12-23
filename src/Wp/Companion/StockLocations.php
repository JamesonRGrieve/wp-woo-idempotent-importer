<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Meta\MetaSync;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use WC_Product;
use WooStockLocations\Location;
use WooStockLocations\Locations;
use WooStockLocations\StockLevels;
use WooStockLocations\Wp\StockLocations as StockLocationsApi;

/**
 * Writes a variant's `location_stock` (Mapping/LocationStockContract) into the wp-woo-stock-locations companion,
 * on the product object before the writer saves it, so an unchanged source still writes nothing. The source's
 * locations are added to the store's (a location the admin added is kept; one from the source takes the
 * source's name and whether it sells online, and is shown on product pages when it doesn't). Without the
 * companion the levels are kept as `_mirror_location_stock` meta and the run warns.
 */
final class StockLocations
{
    private const MIRROR_FIELD = '_mirror_location_stock';

    public function __construct(private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(StockLocationsApi::class);
    }

    public function apply(WC_Product $product, string $gid, ?Values $variant): void
    {
        $levels = $variant?->records('location_stock') ?? [];
        $meta = new WcDataMeta($product);
        if (!self::active()) {
            MetaSync::fields($meta, [self::MIRROR_FIELD => $levels === [] ? null : wp_json_encode(array_map(static fn(Values $level): array => $level->all(), $levels))]);
            if ($levels !== []) {
                $this->log->warning("{$gid}: stock at several locations at its source; activate wp-woo-stock-locations to keep it by location (kept as meta).");
            }

            return;
        }
        MetaSync::fields($meta, [self::MIRROR_FIELD => null]);
        if ($levels === []) {
            // Only drop levels this importer would have written; a product the admin keeps by location stays so
            // unless its source tracks stock (then the source's single count wins, as for any product).
            if (StockLocationsApi::levels($product) !== null && $variant !== null && $variant->bool('manage_stock')) {
                StockLocationsApi::apply($product, null);
            }

            return;
        }
        self::locations($levels);
        $byKey = [];
        foreach ($levels as $level) {
            $byKey[$level->string('key')] = $level->int('quantity');
        }
        StockLocationsApi::apply($product, new StockLevels($byKey));
    }

    /** @param list<Values> $levels */
    private static function locations(array $levels): void
    {
        $store = StockLocationsApi::locations();
        $merged = [];
        foreach ($store->locations as $location) {
            $merged[$location->key] = $location;
        }
        foreach ($levels as $level) {
            $key = $level->string('key');
            $sellable = $level->bool('sellable');
            $merged[$key] = new Location($key, $level->string('name'), $sellable, !$sellable || ($merged[$key] ?? null)?->shown === true);
        }
        $locations = new Locations(array_values($merged));
        if (!$store->equals($locations)) {
            StockLocationsApi::setLocations($locations);
        }
    }
}
