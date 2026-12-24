<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\TrackingContract;
use PHPUnit\Framework\TestCase;

final class TrackingContractTest extends TestCase
{
    public function testAShipmentWithoutANumberIsNoParcel(): void
    {
        self::assertNull(TrackingContract::parcel('gid://x/Shipment/1', ' ', 'Canada Post', null, '2026-09-02T00:00:00Z'));
        self::assertSame([], TrackingContract::parcels([null, TrackingContract::parcel('gid://x/Shipment/1', null, null, null, '2026-09-02T00:00:00Z')]));
    }

    public function testANumberNamedTwiceIsOneParcelWithItsCarrier(): void
    {
        $bare = TrackingContract::parcel('gid://x/Tracking/1', '123', null, null, '2026-09-02T00:00:00Z');
        $label = TrackingContract::parcel('gid://x/Shipment/1', '123', 'Canada Post', 'https://post.example/123', '2026-09-03T00:00:00Z');
        $other = TrackingContract::parcel('gid://x/Shipment/2', '124', null, '', '2026-09-03T00:00:00Z');

        self::assertSame([$label, $other], TrackingContract::parcels([$bare, $label, $other]));
        self::assertSame([$label], TrackingContract::parcels([$label, $bare]));
        self::assertNull($other['url'] ?? null);
    }
}
