<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Mapping;

/**
 * The fields of a mapped subscription (Kind::Subscription), kept in WooCommerce by the wp-woo-selling-plans companion.
 * The source goes on billing it, so an open one is written on hold: only the shop can start it, once the source stopped.
 */
final class SubscriptionContract
{
    public const OPEN = 'open';
    public const CANCELLED = 'cancelled';
    /** It ran all its billings. */
    public const EXPIRED = 'expired';

    /** @return array{variant_gid: string, quantity: int, unit_price: string} */
    public static function line(string $variantGid, int $quantity, string $unitPrice): array
    {
        return ['variant_gid' => $variantGid, 'quantity' => $quantity, 'unit_price' => $unitPrice];
    }

    /**
     * @param string $state OPEN, CANCELLED or EXPIRED
     * @param string $interval SellingPlanContract::DAY, WEEK, MONTH or YEAR
     * @param string $nextBillingAt when the source bills next, ISO 8601
     * @param int $cycles billings so far
     * @param ?int $anchorDay the day of the month it bills on
     * @param list<array{variant_gid: string, quantity: int, unit_price: string}> $lines
     *
     * @return array<string, mixed>
     */
    public static function contract(string $state, string $customerGid, ?string $planGid, string $interval, int $count, ?int $maxCycles, int $cycles, string $nextBillingAt, ?int $anchorDay, ?string $startedAt, ?string $endedAt, string $currency, array $lines): array
    {
        return [
            'state' => $state,
            'customer_gid' => $customerGid,
            'plan_gid' => $planGid,
            'interval' => $interval,
            'count' => $count,
            'max_cycles' => $maxCycles,
            'cycles' => $cycles,
            'next_billing_at' => $nextBillingAt,
            'anchor_day' => $anchorDay,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'currency' => $currency,
            'lines' => $lines,
        ];
    }
}
