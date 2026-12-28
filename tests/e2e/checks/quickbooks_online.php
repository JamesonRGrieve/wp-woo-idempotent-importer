<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * QuickBooks Online's end-to-end checks (the shape is described at checks() in assert.php): item categories, items,
 * customers, invoices and sales receipts in WooCommerce, customers and their companies in FluentCRM. The fake API
 * takes a test access token and realm (wp-config-extra.php).
 */

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Wp\Fluent\FluentCrm;
use Quotes\Kind as LineKind;
use Quotes\Status;

$payments = static fn(WC_Order $order): int => count(array_filter(
    array_map(static fn(object $note): string => is_string($note->content ?? null) ? $note->content : '', wc_get_order_notes(['order_id' => $order->get_id()])),
    static fn(string $note): bool => str_contains($note, 'Payment of'),
));

return [
    'v1' => static function () use ($payments): void {
        $celadon = product('gid://quickbooks_online/Item/2');
        expect($celadon->get_regular_price() === '32.5' && $celadon->get_sku() === 'CEL-1' && $celadon->get_stock_quantity() === 20, 'an inventory item with its price, SKU and quantity on hand');
        expect(wp_get_post_terms($celadon->get_id(), 'product_cat', ['fields' => 'names']) === ['Glazes'], 'in its category');
        expect(product('gid://quickbooks_online/Item/3')->is_virtual() && product('gid://quickbooks_online/Item/4')->get_status() === 'private', 'a service is virtual; an inactive item private');
        $set = product('gid://quickbooks_online/Item/5');
        $bundle = class_exists(WooBundles\Wp\Bundles::class) ? WooBundles\Wp\Bundles::get($set) : null;
        expect(
            $bundle !== null ? array_map(static fn(WooBundles\Item $item): int => $item->productId, $bundle->items) === [$celadon->get_id(), product('gid://quickbooks_online/Item/3')->get_id()] : $set->get_meta('_mirror_bundle') !== '',
            'a group item is a bundle of its lines (in wp-woo-bundles when active, else as meta)',
        );
        $maya = fluentContact('gid://quickbooks_online/Contact/10');
        expect(FluentCrm::string($maya, 'email') === 'maya@qbo.example' && FluentCrm::string($maya, 'company_id') === (string) FluentCrm::id(fluentCompany('gid://quickbooks_online/Company/10')), 'a customer is a contact in its company');
        $invoice = order(Kind::Order, 'gid://quickbooks_online/Invoice/130');
        expect($invoice->get_order_number() === '1037' && money($invoice->get_total()) === '152.45' && $invoice->get_status() === 'completed', 'a paid invoice with its total');
        expect(money($invoice->get_total_tax()) === '7.95' && money($invoice->get_discount_total()) === '10.00' && money($invoice->get_shipping_total()) === '12.00', 'its tax, discount and shipping');
        expect(count($invoice->get_items()) === 3 && $invoice->get_customer_id() === user('gid://quickbooks_online/Customer/10')->ID, "its lines (a bundle's own) and customer");
        expect($payments($invoice) === 1, 'its payment, as a note');
        expect(order(Kind::Order, 'gid://quickbooks_online/Invoice/131')->get_status() === 'pending', 'an unpaid invoice is pending payment');
        $receipt = order(Kind::Order, 'gid://quickbooks_online/SalesReceipt/140');
        expect($receipt->get_status() === 'completed' && user('gid://quickbooks_online/Customer/12')->user_email === 'customer-12@quickbooks-online.invalid' && $receipt->get_customer_id() === user('gid://quickbooks_online/Customer/12')->ID && $receipt->get_payment_method_title() === 'Cash', 'a sales receipt to a customer without an email, theirs by a placeholder address');
        expect(product('gid://quickbooks_online/Item/2')->get_stock_quantity() === 20, 'mirroring sales did not reduce stock');
        $pending = quote('gid://quickbooks_online/Estimate/140');
        $accepted = quote('gid://quickbooks_online/Estimate/141');
        if ($pending !== null && $accepted !== null) {
            expect($pending->number === 'E-21' && $pending->stored === Status::Sent && $pending->customer === user('gid://quickbooks_online/Customer/10')->ID && ($pending->address['email'] ?? '') === 'maya@qbo.example' && $pending->note === 'Ready in two weeks.', 'a pending estimate is a sent quote, with its customer, email and message');
            expect(quoted($pending) === '72.00' && $pending->lines[0]->product === $celadon->get_id() && $pending->lines[1]->kind === LineKind::Shipping, 'its items with the discount taken off, and its shipping');
            expect($accepted->stored === Status::Accepted && $accepted->order === 0 && quoted($accepted) === '45.00', 'an accepted estimate without an invoice is accepted, with no order yet');
        }
    },
    'v2' => static function () use ($payments): void {
        $celadon = product('gid://quickbooks_online/Item/2');
        expect($celadon->get_regular_price() === '34' && $celadon->get_stock_quantity() === 18, 'price and quantity on hand updated');
        expect(FluentCrm::string(fluentContact('gid://quickbooks_online/Contact/11'), 'phone') === '(503) 555-0111', 'a changed phone');
        $settled = order(Kind::Order, 'gid://quickbooks_online/Invoice/131');
        expect($settled->get_status() === 'completed' && $payments($settled) === 1, 'a payment settles the invoice');
        expect($payments(order(Kind::Order, 'gid://quickbooks_online/Invoice/130')) === 1, 'payments are not noted twice');
        $credit = $settled->get_refunds();
        expect(count($credit) === 1 && money($credit[0]->get_amount()) === '15.00' && $settled->get_status() === 'completed', 'a credit memo a payment applied to the invoice is a refund on its order');
        $receipt = order(Kind::Order, 'gid://quickbooks_online/SalesReceipt/140');
        $refunds = $receipt->get_refunds();
        expect(count($refunds) === 1 && money($refunds[0]->get_amount()) === '3.00' && $receipt->get_status() === 'completed', "a refund receipt is a refund on its sale's order, which keeps its status");
        $rejected = quote('gid://quickbooks_online/Estimate/140');
        $invoiced = quote('gid://quickbooks_online/Estimate/141');
        $closed = quote('gid://quickbooks_online/Estimate/142');
        if ($rejected !== null && $invoiced !== null && $closed !== null) {
            expect($rejected->stored === Status::Declined, 'a rejected estimate is declined');
            expect($invoiced->stored === Status::Accepted && $invoiced->order === $settled->get_id(), 'an estimate that became an invoice names its order');
            expect($closed->stored === Status::Declined, 'a closed estimate without an invoice is declined');
        }
    },
    'intact' => static function (): void {
        expect(FluentCrm::string(fluentContact('gid://quickbooks_online/Contact/10'), 'email') === 'maya@qbo.example', 'the QuickBooks contact is untouched');
        expect(order(Kind::Order, 'gid://quickbooks_online/Invoice/130')->get_order_number() === '1037', 'the QuickBooks invoice is untouched');
    },
];
