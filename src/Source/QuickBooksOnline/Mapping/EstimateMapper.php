<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Source\QuickBooksOnline\Mapping;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\QuoteContract;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Support\Decimal;

/**
 * An estimate (the reader adds its customer and the home currency) → a quote of wp-woo-quotes.
 *
 * - Number, date, expiration date (good through that day), currency, customer, billing email and address, and the
 *   message for the customer as the note.
 * - Its item lines (a bundle's own lines in its place) and shipping, without tax; the discount is taken off the item
 *   lines in proportion. A line is taxed when it has a tax code other than NON and the estimate has tax.
 * - Status (`TxnStatus`): Pending → sent; Accepted → accepted; Rejected → declined. Closed, or any status with an invoice
 *   made from it (`LinkedTxn`) → accepted, with that invoice's order; Closed without one → declined, with a warning.
 */
final class EstimateMapper implements Mapper
{
    public const CLOSED = 'QuickBooks Online estimate %s is closed and names no invoice; kept as declined.';

    private const VERSION = 1;
    private const NOT_TAXED = 'NON';
    /** The day in front of an ISO 8601 time. */
    private const DAY_LENGTH = 10;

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
    public function map(Node $node): Desired
    {
        $customer = $node->child('customer');
        $lines = is_array($node->raw()['Line'] ?? null) ? $node->list('Line') : [];
        $discounts = array_filter($lines, static fn(Node $line): bool => $line->optionalString('DetailType') === 'DiscountLineDetail');
        $number = Fields::text($node, 'DocNumber') ?? Fields::sourceId($node);
        $invoice = self::invoice($node);
        $taxed = !Decimal::isZero($node->child('TxnTaxDetail')?->optionalDecimal('TotalTax'));
        $closed = Fields::text($node, 'TxnStatus') === 'Closed' && $invoice === null;

        return new Desired(Kind::Quote, $node->id(), [
            'name' => $number,
            'issued_on' => Fields::text($node, 'TxnDate') ?? self::createdOn($node) ?? throw new SourceError("QuickBooks Online estimate {$number} has no date."),
            'expires_on' => Fields::text($node, 'ExpirationDate'),
            'currency' => Fields::ref($node, 'CurrencyRef') ?? $node->optionalString('home_currency') ?? throw new SourceError('QuickBooks Online named no currency.'),
            'customer_gid' => $customer === null ? null : Fields::id('Customer', $customer->string('Id')),
            'email' => Fields::email($node, 'BillEmail') ?? ($customer === null ? null : Fields::email($customer, 'PrimaryEmailAddr')),
            'billing' => $customer === null ? SaleMapper::bare($node->child('BillAddr')) : CustomerMapper::address($customer, $node->child('BillAddr')),
            'note' => Fields::ref($node, 'CustomerMemo'),
            'status' => $invoice !== null ? QuoteContract::ACCEPTED : match (Fields::text($node, 'TxnStatus')) {
                'Accepted' => QuoteContract::ACCEPTED,
                'Rejected', 'Closed' => QuoteContract::DECLINED,
                default => QuoteContract::SENT,
            },
            'order_gid' => $invoice,
            'lines' => QuoteContract::discounted(
                array_map(static fn(Node $line): array => self::line($line, $taxed), SaleMapper::itemLines($lines)),
                Fields::sum(array_values(array_map(static fn(Node $line): string => Fields::amount($line, 'Amount') ?? '0', $discounts))),
            ),
            'total' => Decimal::normalise(Fields::amount($node, 'TotalAmt') ?? '0'),
        ], warnings: $closed ? [sprintf(self::CLOSED, $number)] : []);
    }

    private static function createdOn(Node $estimate): ?string
    {
        $created = Fields::created($estimate);

        return $created === null ? null : substr($created, 0, self::DAY_LENGTH);
    }

    /** The identity of the invoice made from the estimate. */
    private static function invoice(Node $estimate): ?string
    {
        foreach (is_array($estimate->raw()['LinkedTxn'] ?? null) ? $estimate->list('LinkedTxn') : [] as $linked) {
            if ($linked->optionalString('TxnType') === SaleMapper::INVOICE) {
                return Fields::id(SaleMapper::INVOICE, $linked->string('TxnId'));
            }
        }

        return null;
    }

    /** @return array{type: string, product_gid: ?string, variant_gid: ?string, name: string, quantity: string, price: string, amount: string, taxable: bool} */
    private static function line(Node $line, bool $taxed): array
    {
        $detail = $line->requiredChild('SalesItemLineDetail');
        $item = Fields::ref($detail, 'ItemRef');
        $shipping = $item === SaleMapper::SHIPPING_ITEM;
        $amount = Decimal::normalise(Fields::amount($line, 'Amount') ?? '0');
        $names = array_unique(array_filter([Fields::refName($detail, 'ItemRef'), Fields::text($line, 'Description')], static fn(?string $name): bool => $name !== null));

        return QuoteContract::line(
            $shipping ? QuoteContract::SHIPPING : QuoteContract::ITEM,
            $item === null || $shipping ? null : Fields::id('Item', $item),
            $item === null || $shipping ? null : Fields::id('Variant', $item),
            $names === [] ? ($shipping ? 'Shipping' : 'Item') : implode(': ', $names),
            Decimal::normalise(Fields::amount($detail, 'Qty') ?? '1'),
            Decimal::normalise(Fields::amount($detail, 'UnitPrice') ?? $amount),
            $amount,
            $taxed && !in_array(Fields::ref($detail, 'TaxCodeRef'), [null, self::NOT_TAXED], true),
        );
    }
}
