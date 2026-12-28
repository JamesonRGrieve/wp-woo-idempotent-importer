<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Shopify\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\TrackingContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/** Order → WooCommerce order, with refunds, fulfillments, transactions and timeline comments. */
final class OrderMapper implements Mapper
{
    private const VERSION = 3;
    /** A fulfillment's status when it was cancelled. */
    private const CANCELLED = 'CANCELLED';
    private const COMMENT_EVENT = 'CommentEvent';
    private const PAYMENT_KINDS = ['SALE', 'CAPTURE'];
    private const SUCCESS = 'SUCCESS';
    private const FINANCIAL_STATUS = [
        'PENDING' => 'pending',
        'AUTHORIZED' => 'on-hold',
        'PARTIALLY_PAID' => 'on-hold',
        'PAID' => 'processing',
        'PARTIALLY_REFUNDED' => 'processing',
        'REFUNDED' => 'refunded',
        'VOIDED' => 'cancelled',
        'EXPIRED' => 'cancelled',
    ];
    private const DONE_FULFILLMENT = ['FULFILLED', 'FULFILLMENT_NOT_REQUIRED'];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Order;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $financial = $node->optionalString('displayFinancialStatus');
        $fulfillment = $node->string('displayFulfillmentStatus');
        $fees = [];
        foreach ($node->list('additionalFees') as $fee) {
            $fees[] = ['name' => $fee->string('name'), 'total' => Fields::moneyOrZero($fee, 'price'), 'taxes' => Fields::taxLines($fee->list('taxLines'))];
        }
        foreach (['Duties' => 'originalTotalDutiesSet', 'Tip' => 'totalTipReceivedSet'] as $name => $field) {
            $amount = Fields::money($node, $field);
            if ($amount !== null && $amount !== '0') {
                $fees[] = ['name' => $name, 'total' => $amount, 'taxes' => []];
            }
        }

        return new Desired(Kind::Order, $node->id(), [
            ...OrderParts::common($node, $node->list('shippingLines')),
            'number' => $node->int('number'),
            'status' => self::status($node->optionalString('cancelledAt'), $financial, $fulfillment),
            'financial_status' => $financial,
            'fulfillment_status' => $fulfillment,
            'processed_at' => $node->string('processedAt'),
            'cancelled_at' => $node->optionalString('cancelledAt'),
            'cancel_reason' => $node->optionalString('cancelReason'),
            'closed_at' => $node->optionalString('closedAt'),
            'customer_note' => $node->optionalString('note'),
            'test' => $node->bool('test'),
            'source_name' => $node->optionalString('sourceName'),
            'locale' => $node->optionalString('customerLocale'),
            'risk_level' => $node->optionalString('riskLevel'),
            'payment_method_title' => implode(', ', $node->strings('paymentGatewayNames')),
            'transaction_id' => self::transactionId($node),
            'fees' => $fees,
            'refunds' => array_map(self::refund(...), $node->list('refunds')),
            'fulfillments' => array_map(self::fulfillment(...), $node->list('fulfillments')),
            'transactions' => array_map(self::transaction(...), $node->list('transactions')),
            'notes' => [...self::notes($node), ...array_map(self::fulfillmentNote(...), $node->list('fulfillments'))],
            'tracking' => self::tracking($node),
        ]);
    }

    /** The first successful payment's authorization code (else its GID): WooCommerce's transaction id. */
    private static function transactionId(Node $order): ?string
    {
        foreach ($order->list('transactions') as $transaction) {
            if (in_array($transaction->string('kind'), self::PAYMENT_KINDS, true) && $transaction->string('status') === self::SUCCESS) {
                return $transaction->optionalString('authorizationCode') ?? $transaction->id();
            }
        }

        return null;
    }

    /** @return array{gid: string, created_at: string, author: null, message: string} */
    private static function fulfillmentNote(Node $fulfillment): array
    {
        $tracking = array_map(static fn(Node $t): string => trim(implode(' ', array_filter([
            $t->optionalString('company'), $t->optionalString('number'), $t->optionalString('url'),
        ]))), $fulfillment->list('trackingInfo'));

        return [
            'gid' => $fulfillment->id(),
            'created_at' => $fulfillment->string('createdAt'),
            'author' => null,
            'message' => "Shopify fulfillment {$fulfillment->string('name')} ({$fulfillment->string('status')})"
                . ($tracking === [] ? '' : ': ' . implode('; ', $tracking)),
        ];
    }

    /** Shopify's financial + fulfillment state → the WooCommerce order status. */
    public static function status(?string $cancelledAt, ?string $financial, string $fulfillment): string
    {
        $status = self::FINANCIAL_STATUS[$financial ?? 'PENDING'] ?? 'pending';
        if ($cancelledAt !== null && $status !== 'refunded') {
            return 'cancelled';
        }
        if ($status === 'processing' && in_array($fulfillment, self::DONE_FULFILLMENT, true)) {
            return 'completed';
        }

        return $status;
    }

    /** @return array<string, mixed> */
    private static function refund(Node $refund): array
    {
        return [
            'gid' => $refund->id(),
            'created_at' => $refund->optionalString('createdAt'),
            'note' => $refund->optionalString('note'),
            'amount' => Fields::moneyOrZero($refund, 'totalRefundedSet'),
            'lines' => array_map(static fn(Node $line): array => [
                'line_item_gid' => $line->requiredChild('lineItem')->id(),
                'quantity' => $line->int('quantity'),
                'restock_type' => $line->string('restockType'),
                'subtotal' => Fields::moneyOrZero($line, 'subtotalSet'),
                'tax' => Fields::moneyOrZero($line, 'totalTaxSet'),
            ], $refund->list('refundLineItems')),
        ];
    }

    /** @return array<string, mixed> */
    private static function fulfillment(Node $fulfillment): array
    {
        return [
            'gid' => $fulfillment->id(),
            'name' => $fulfillment->string('name'),
            'status' => $fulfillment->string('status'),
            'created_at' => $fulfillment->string('createdAt'),
            'delivered_at' => $fulfillment->optionalString('deliveredAt'),
            'tracking' => array_map(static fn(Node $tracking): array => [
                'company' => $tracking->optionalString('company'),
                'number' => $tracking->optionalString('number'),
                'url' => $tracking->optionalString('url'),
            ], $fulfillment->list('trackingInfo')),
        ];
    }

    /** @return array<string, mixed> */
    private static function transaction(Node $transaction): array
    {
        return [
            'gid' => $transaction->id(),
            'kind' => $transaction->string('kind'),
            'status' => $transaction->string('status'),
            'gateway' => $transaction->optionalString('gateway'),
            'processed_at' => $transaction->optionalString('processedAt'),
            'authorization' => $transaction->optionalString('authorizationCode'),
            'amount' => Fields::moneyOrZero($transaction, 'amountSet'),
        ];
    }

    /** @return list<array{gid: string, created_at: string, author: ?string, message: string}> */
    private static function notes(Node $order): array
    {
        $notes = [];
        foreach ($order->list('events') as $event) {
            if ($event->typename() === self::COMMENT_EVENT) {
                $notes[] = [
                    'gid' => $event->id(),
                    'created_at' => $event->string('createdAt'),
                    'author' => $event->child('author')?->optionalString('name'),
                    'message' => $event->string('rawMessage'),
                ];
            }
        }

        return $notes;
    }

    /** @return list<array{gid: string, number: string, carrier: ?string, url: ?string, shipped_at: string}> */
    private static function tracking(Node $order): array
    {
        $parcels = [];
        foreach ($order->list('fulfillments') as $fulfillment) {
            foreach ($fulfillment->string('status') === self::CANCELLED ? [] : $fulfillment->list('trackingInfo') as $index => $tracking) {
                $parcels[] = TrackingContract::parcel("{$fulfillment->id()}#{$index}", $tracking->optionalString('number'), $tracking->optionalString('company'), $tracking->optionalString('url'), $fulfillment->string('createdAt'));
            }
        }

        return TrackingContract::parcels($parcels);
    }
}
