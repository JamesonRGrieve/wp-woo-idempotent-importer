<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Lightspeed\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * A Lightspeed return → a return on its order, kept by wp-woo-returns. It moves no money: a refund for it is a credit
 * note, which the order mapper mirrors.
 */
final class ReturnMapper implements Mapper
{
    private const VERSION = 1;
    /** The statuses the reference lists (developers.lightspeedhq.com/ecom/endpoints/return/). */
    private const STATUSES = [
        'new' => 'requested',
        'pending' => 'requested',
        'authorized' => 'approved',
        'repaired' => 'completed',
        'refunded' => 'completed',
        'rejected' => 'rejected',
        'cancelled' => 'cancelled',
    ];

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Return;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): Desired
    {
        $name = Fields::sourceId($node);
        $source = $node->string('status');
        $status = self::STATUSES[$source] ?? throw new Unsupported("Return {$name} has the status \"{$source}\", which Lightspeed's reference doesn't list.");
        $items = [];
        foreach ($node->list('orderProducts') as $line) {
            $quantity = $line->int('quantity');
            if ($quantity > 0) {
                $items[] = ['line_item_gid' => Fields::id('OrderProduct', $line->int('id')), 'quantity' => $quantity];
            }
        }
        if ($items === []) {
            throw new Unsupported("Return {$name} brings nothing back.");
        }
        $order = Fields::id('Order', $node->int('orderId'));

        return new Desired(Kind::Return, $node->id(), [
            'name' => $name,
            'order_gids' => [$order],
            'refunds' => [],
            'no_receipt' => null,
            'request' => [
                'order_gid' => $order,
                'status' => $status,
                'items' => $items,
                'created_at' => Fields::time($node, 'createdAt'),
                'reason' => Fields::text($node, 'returnReason'),
                'note' => Fields::text($node, 'staffNote'),
            ],
        ]);
    }
}
