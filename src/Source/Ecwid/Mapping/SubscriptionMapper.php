<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Ecwid\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SubscriptionContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * A recurring subscription → a subscription contract on the items of its order template, at their prices, with the next
 * charge Ecwid plans. One whose last charge failed, or waits for the customer's bank, is still open. The card stays with
 * Ecwid's payment provider.
 */
final class SubscriptionMapper implements Mapper
{
    private const VERSION = 1;
    private const STATES = [
        'ACTIVE' => SubscriptionContract::OPEN,
        'LAST_CHARGE_FAILED' => SubscriptionContract::OPEN,
        'REQUIRES_PAYMENT_CONFIRMATION' => SubscriptionContract::OPEN,
        'CANCELLED' => SubscriptionContract::CANCELLED,
    ];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Subscription;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $id = Fields::sourceId($node);
        $status = $node->string('status');
        $state = self::STATES[$status] ?? throw new SourceError("Ecwid subscription {$id} has the unknown status {$status}.");
        $customer = Fields::linkedId($node, 'customerId') ?? throw new Unsupported("Subscription {$id} belongs to no customer account.");
        $charge = $node->requiredChild('chargeSettings');
        $source = $charge->string('recurringInterval');
        $count = $charge->optionalInt('recurringIntervalCount') ?? 1;
        [$interval, $count] = PlanMapper::every("Subscription {$id}", $source, $count);
        $products = [];
        $lines = [];
        foreach ($node->child('orderTemplate')?->list('items') ?? [] as $item) {
            $product = Fields::linkedId($item, 'productId') ?? throw new Unsupported("Subscription {$id} renews \"{$item->optionalString('name')}\", which is no product of the store.");
            $products[$product] = $product;
            $lines[] = SubscriptionContract::line(Fields::variantId($product, Fields::linkedId($item, 'combinationId')), $item->int('quantity'), Decimal::normalise($item->decimal('price')));
        }
        if ($lines === []) {
            throw new Unsupported("Subscription {$id} names no item, so there is no product to renew.");
        }
        $started = Fields::requiredTime($node, 'created');

        return new Desired(Kind::Subscription, $node->id(), SubscriptionContract::contract(
            $state,
            Fields::customerId($customer),
            count($products) === 1 ? PlanMapper::gid($products[array_key_first($products)], $source, $count) : null,
            $interval,
            $count,
            null,
            count($node->list('orders')),
            Fields::time($node, 'nextCharge') ?? $started,
            null,
            $started,
            $state === SubscriptionContract::OPEN ? null : Fields::time($node, 'cancelled'),
            $node->string('currency'),
            $lines,
        ));
    }
}
