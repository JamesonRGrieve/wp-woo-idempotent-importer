<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\Wave\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\QuoteContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * An estimate → a quote of wp-woo-quotes.
 *
 * - Number, estimate date, due date (good through that day), currency, the customer with their email, name and address,
 *   and the memo as the note.
 * - Its items, without tax; the discount is taken off them in proportion. An item with a sales tax is taxed.
 * - Status: draft and approved (not sent yet) → draft; sent, viewed and expired → sent (the due date makes it expired);
 *   accepted and converted → accepted; rejected → declined. A deleted estimate is retired. Wave doesn't say which invoice
 *   an estimate became, so the quote links to no order.
 */
final class EstimateMapper implements Mapper
{
    private const VERSION = 1;
    private const DELETED = 'DELETED';

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Quote;
    }

    #[\Override]
    public function version(): int
    {
        return self::VERSION;
    }

    #[\Override]
    public function map(Node $node): ?Desired
    {
        $status = $node->string('status');
        if ($status === self::DELETED) {
            return null;
        }
        $customer = $node->requiredChild('customer');
        $email = Fields::text($customer, 'email');
        $number = $node->string('estimateNumber');

        return new Desired(Kind::Quote, $node->id(), [
            'name' => $number,
            'issued_on' => Fields::text($node, 'estimateDate') ?? throw new SourceError("Wave estimate {$number} has no date."),
            'expires_on' => Fields::text($node, 'dueDate'),
            'currency' => $node->requiredChild('currency')->string('code'),
            'customer_gid' => Fields::linked('Customer', $customer),
            'email' => $email === null ? null : strtolower($email),
            'billing' => CustomerMapper::billing($customer),
            'note' => Fields::text($node, 'memo'),
            'status' => match ($status) {
                'DRAFT', 'APPROVED' => QuoteContract::DRAFT,
                'SENT', 'VIEWED', 'EXPIRED' => QuoteContract::SENT,
                'ACCEPTED', 'CONVERTED' => QuoteContract::ACCEPTED,
                'REJECTED' => QuoteContract::DECLINED,
                default => throw new SourceError("Wave estimate {$number} has the unknown status {$status}."),
            },
            'order_gid' => null,
            'lines' => QuoteContract::discounted(
                array_map(self::line(...), is_array($node->raw()['items'] ?? null) ? $node->list('items') : []),
                Fields::money($node, 'discountTotal'),
            ),
            'total' => Fields::money($node, 'total'),
        ]);
    }

    /** @return array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool} */
    private static function line(Node $item): array
    {
        $product = $item->requiredChild('product');
        $id = Fields::recordId($product->string('id'));
        $amount = Fields::money($item, 'subtotal');
        $names = array_unique(array_filter([$product->optionalString('name'), Fields::text($item, 'description')], static fn(?string $name): bool => $name !== null));

        return QuoteContract::line(
            QuoteContract::ITEM,
            Fields::id('Product', $id),
            Fields::id('Variant', $id),
            $names === [] ? 'Item' : implode(': ', $names),
            Decimal::normalise(Fields::text($item, 'quantity') ?? '1'),
            Decimal::normalise(Fields::text($item, 'unitPrice') ?? $amount),
            $amount,
            $item->list('taxes') !== [],
        );
    }
}
