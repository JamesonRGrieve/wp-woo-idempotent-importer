<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Magento\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * An Adobe Commerce return (RMA) → a return on its order, kept by wp-woo-returns. It moves no money: a refund for it is a
 * credit memo, which the order mapper mirrors. The spec names no statuses; these are Adobe Commerce's own.
 */
final class ReturnMapper implements Mapper
{
    private const VERSION = 1;
    private const STATUSES = [
        'pending' => 'requested',
        'authorized' => 'approved',
        'partial_authorized' => 'approved',
        'received' => 'received',
        'received_on_item' => 'received',
        'approved' => 'received',
        'approved_on_item' => 'received',
        'rejected_on_item' => 'received',
        'processed_closed' => 'completed',
        'rejected' => 'rejected',
        'denied' => 'rejected',
        'closed' => 'cancelled',
    ];
    /** The furthest a return got says how many come back. */
    private const QUANTITIES = ['qty_returned', 'qty_approved', 'qty_authorized', 'qty_requested'];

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
        $name = $node->string('increment_id');
        $source = $node->string('status');
        $status = self::STATUSES[$source] ?? throw new Unsupported("Return {$name} has the status \"{$source}\", which isn't one of Adobe Commerce's own.");
        $items = [];
        foreach ($node->list('items') as $item) {
            $line = $item->optionalInt('line_id');
            if ($line === null) {
                throw new Unsupported("Return {$name} names a line its order doesn't have.");
            }
            foreach (self::QUANTITIES as $field) {
                $quantity = $item->optionalInt($field) ?? 0;
                if ($quantity > 0) {
                    $items[] = ['line_item_gid' => Fields::id('OrderItem', $line), 'quantity' => $quantity];
                    break;
                }
            }
        }
        if ($items === []) {
            throw new Unsupported("Return {$name} brings nothing back.");
        }
        $order = Fields::id('Order', $node->int('order_id'));

        return new Desired(Kind::Return, $node->id(), [
            'name' => $name,
            'order_gids' => [$order],
            'refunds' => [],
            'no_receipt' => null,
            'request' => ['order_gid' => $order, 'status' => $status, 'items' => $items, 'created_at' => Fields::time($node, 'date_requested')],
        ]);
    }
}
