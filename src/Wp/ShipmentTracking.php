<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp;

use DateTimeImmutable;
use DateTimeZone;
use IdempotentImporter\Mapping\Values;
use WC_Order;

/**
 * An order's tracking numbers (Mapping\TrackingContract) in the order meta Advanced Shipment Tracking for WooCommerce
 * reads (its `_wc_shipment_tracking_items`), so its customers see them on their order and in its emails once that plugin
 * is active. Written as meta and not through the plugin: its own function adds an order note each time and gives each
 * number a new id. Numbers the shop entered are kept.
 */
final class ShipmentTracking
{
    private const META = '_wc_shipment_tracking_items';
    private const SOURCE = 'idempotent-importer';

    /** @param list<Values> $parcels */
    public static function set(WC_Order $order, array $parcels): void
    {
        $current = $order->get_meta(self::META);
        $current = is_array($current) ? array_values($current) : [];
        $items = array_values(array_filter($current, static fn(mixed $item): bool => !is_array($item) || ($item['source'] ?? null) !== self::SOURCE));
        foreach ($parcels as $parcel) {
            $items[] = self::item($parcel);
        }
        if ($items === $current) {
            return;
        }
        if ($items === []) {
            $order->delete_meta_data(self::META);
        } else {
            $order->update_meta_data(self::META, $items);
        }
    }

    /** @return array<string, int|string> */
    private static function item(Values $parcel): array
    {
        $carrier = $parcel->nullableString('carrier') ?? '';
        $url = $parcel->nullableString('url') ?? '';

        return [
            // A carrier the plugin knows by this name gets its own link; for another, the source's link is used.
            'tracking_provider' => $carrier,
            'custom_tracking_provider' => $url === '' ? '' : $carrier,
            'custom_tracking_link' => esc_url_raw($url),
            'tracking_number' => $parcel->string('number'),
            'tracking_product_code' => '',
            'date_shipped' => (new DateTimeImmutable($parcel->string('shipped_at')))->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0)->getTimestamp(),
            'source' => self::SOURCE,
            'tracking_id' => md5($parcel->string('gid')),
        ];
    }
}
