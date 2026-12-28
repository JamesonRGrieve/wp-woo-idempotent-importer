<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\BigCommerce\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;

/**
 * A BigCommerce return → a return on its order, kept by wp-woo-returns. It moves no money: a refund for it is one of the
 * order's refunds, which the order mapper mirrors. BigCommerce says of a return only that it is open, in progress, closed
 * or cancelled; how far one in progress got, and whether a closed one was declined, is read from its items.
 */
final class ReturnMapper implements Mapper
{
    private const VERSION = 1;
    private const ARRIVED = ['RECEIVED', 'RESOLVED'];
    private const DECLINED = 'DECLINE';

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
        $name = $node->string('rma');
        $source = $node->string('status');
        $lines = $node->list('items');
        $status = match ($source) {
            'OPEN' => 'requested',
            'IN_PROGRESS' => self::arrived($lines) ? 'received' : 'approved',
            'CLOSED' => self::declined($lines) ? 'rejected' : 'completed',
            'CANCELLED' => 'cancelled',
            default => throw new Unsupported("Return {$name} has the status \"{$source}\", which BigCommerce's reference doesn't list."),
        };
        $items = [];
        $reasons = [];
        foreach ($lines as $line) {
            $quantity = $line->int('quantity');
            if ($quantity > 0) {
                $items[] = ['line_item_gid' => Fields::id('OrderProduct', $line->int('line_id')), 'quantity' => $quantity];
                $reasons[] = $line->requiredChild('reasonSnapshot')->requiredChild('name')->string('forMerchant');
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
            'request' => [
                'order_gid' => $order,
                'status' => $status,
                'items' => $items,
                'created_at' => Fields::requiredTime($node, 'dateSubmitted'),
                'reason' => implode('; ', array_unique($reasons)),
                'note' => $node->optionalString('note'),
            ],
        ]);
    }

    /** @param list<Node> $lines */
    private static function arrived(array $lines): bool
    {
        return array_filter($lines, static fn(Node $line): bool => in_array($line->string('status'), self::ARRIVED, true)) !== [];
    }

    /** @param list<Node> $lines */
    private static function declined(array $lines): bool
    {
        return array_filter($lines, static fn(Node $line): bool => $line->requiredChild('resolution')->string('outcome') !== self::DECLINED) === [];
    }
}
