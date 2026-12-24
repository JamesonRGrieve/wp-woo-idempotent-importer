<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The `tracking` field of a mapped order: what the customer follows their parcels with, one entry per tracking number
 * (Wp\ShipmentTracking keeps them where Advanced Shipment Tracking for WooCommerce reads them).
 */
final class TrackingContract
{
    /** @return array{gid: string, number: string, carrier: ?string, url: ?string, shipped_at: string}|null null without a number */
    public static function parcel(string $gid, ?string $number, ?string $carrier, ?string $url, string $shippedAt): ?array
    {
        $number = trim($number ?? '');

        return $number === '' ? null : ['gid' => $gid, 'number' => $number, 'carrier' => $carrier, 'url' => $url === '' ? null : $url, 'shipped_at' => $shippedAt];
    }

    /**
     * An order's parcels, each number once: the entry that knows most of it.
     *
     * @param array<array-key, array{gid: string, number: string, carrier: ?string, url: ?string, shipped_at: string}|null> $parcels
     *
     * @return list<array{gid: string, number: string, carrier: ?string, url: ?string, shipped_at: string}>
     */
    public static function parcels(array $parcels): array
    {
        $byNumber = [];
        foreach ($parcels as $parcel) {
            if ($parcel === null) {
                continue;
            }
            $known = $byNumber["#{$parcel['number']}"] ?? null;
            if ($known === null || ($known['carrier'] === null && $parcel['carrier'] !== null)) {
                $byNumber["#{$parcel['number']}"] = $parcel;
            }
        }

        return array_values($byNumber);
    }
}
