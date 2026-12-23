<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Companion;

use DateTimeImmutable;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Wp\Log;
use IdempotentImporter\Wp\Writer\Targets;
use InvalidArgumentException;
use WooReturns\Resolution;
use WooReturns\ReturnItem;
use WooReturns\ReturnRequest;
use WooReturns\ReturnStatus;
use WooReturns\Wp\Returns as ReturnsApi;

/**
 * Writes a return's `no_receipt` part (a no-receipt return at a till, Square's ReturnMapper) into the
 * wp-woo-returns companion as a return with no original order, keyed by the return's gid, so a re-run writes
 * nothing when it is unchanged. Items name the product their variation was mirrored to, or only what the till
 * called them; nothing is restocked (the source keeps stock, as for refunds). WooCommerce refunds need an order,
 * so the refunded money is kept on the return and is not in WooCommerce's refund reports.
 *
 * Without the companion the return is kept in an option and reported as not mirrored (unsupported), with a message
 * to activate it, since nothing else in WooCommerce can hold it; it is written on the first run after activation.
 */
final class Returns
{
    public const PENDING_OPTION = 'idempotent_importer_pending_returns';
    /** An item the till sold with no product and no name (a custom amount). */
    private const UNNAMED = 'Custom amount';

    public function __construct(private readonly Targets $targets, private readonly Log $log) {}

    public static function active(): bool
    {
        return class_exists(ReturnsApi::class);
    }

    /** Whether $id is a return in wp-woo-returns. */
    public static function exists(int $id): bool
    {
        return self::active() && ReturnsApi::get($id) !== null;
    }

    /**
     * Writes the return with no original order; returns its wp-woo-returns id, or null when there is none.
     *
     * @throws Unsupported when there is one and the companion isn't active (WooCommerce alone can't hold it)
     * @throws SourceError when wp-woo-returns refuses it
     */
    public function noReceipt(string $gid, ?Values $return): ?int
    {
        $this->keepPending($gid, $return);
        if ($return === null) {
            return null;
        }
        if (!self::active()) {
            throw new Unsupported('a return with no original order (no receipt); activate wp-woo-returns to keep it (kept in the ' . self::PENDING_OPTION . ' option until then).');
        }
        try {
            return ReturnsApi::upsert($gid, $this->request($gid, $return));
        } catch (InvalidArgumentException $e) {
            throw new SourceError("{$gid}: wp-woo-returns refused the return with no original order: {$e->getMessage()}");
        }
    }

    private function request(string $gid, Values $return): ReturnRequest
    {
        $customerGid = $return->nullableString('customer_gid');
        $createdAt = $return->nullableString('created_at');

        return new ReturnRequest(
            null,
            array_map($this->item(...), $return->records('items')),
            ReturnStatus::from($return->string('status')),
            reason: $return->nullableString('note') ?? '',
            resolution: Resolution::from($return->string('resolution')),
            externalId: $gid,
            requestedAt: $createdAt === null ? null : new DateTimeImmutable($createdAt),
            customerId: $customerGid === null ? null : $this->targets->require(Kind::Customer, $customerGid),
            refundTotal: $return->string('total'),
            currency: $return->nullableString('currency'),
        );
    }

    private function item(Values $item): ReturnItem
    {
        $variantGid = $item->nullableString('variant_gid');
        // A variation the source no longer has was never mirrored: the item keeps its name.
        $productId = $variantGid === null ? null : $this->targets->links->targetId(Kind::Variant, $variantGid);
        $name = $item->string('name');

        return new ReturnItem(null, $item->int('quantity'), false, $productId, $name === '' && $productId === null ? self::UNNAMED : $name, $item->string('amount'));
    }

    /** Keeps the return in the pending option while the companion is inactive, and drops it once it isn't needed. */
    private function keepPending(string $gid, ?Values $return): void
    {
        $pending = get_option(self::PENDING_OPTION, []);
        $pending = is_array($pending) ? $pending : [];
        $wanted = $return === null || self::active() ? null : wp_json_encode($return->all());
        if (($pending[$gid] ?? null) === $wanted) {
            return;
        }
        if ($wanted === null) {
            unset($pending[$gid]);
        } else {
            $pending[$gid] = $wanted;
            $this->log->warning("{$gid}: kept in the " . self::PENDING_OPTION . ' option until wp-woo-returns is active.');
        }
        update_option(self::PENDING_OPTION, $pending, false);
    }
}
