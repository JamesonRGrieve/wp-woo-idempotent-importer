<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Support\Read;
use IdempotentImporter\Wp\Companion\Returns;
use IdempotentImporter\Wp\Meta\WcDataMeta;
use IdempotentImporter\Wp\OrdersByMeta;
use WC_Order;
use WC_Order_Item_Tax;
use WC_Order_Refund;

/**
 * Return orders (and accounting credits applied to invoices, and refund receipts) → WooCommerce refunds on the
 * mirrored sales they return from: the returned lines (pointing at the sale's line items, with their tax) and the
 * return's total; a credit's own lines, which name no line of the sale, are kept on the refund. No money moves and nothing is restocked.
 * Each refund carries the return's identity (OrderWriter::RETURN_META), so rebuilding the sale order keeps
 * it, and is rebuilt here whenever the return changes. Money a refund on the sale order itself already
 * mirrors (the same Square refund) isn't counted again: the return then refunds its lines at no amount. The
 * sale order keeps the status its own source gives it. The link's target is the first sale order.
 *
 * With wp-woo-returns active, each return on a sale is also kept there as a return, made from its refund.
 *
 * A no-receipt return (`no_receipt`, goods sold on no order) has no sale to refund: it is written to wp-woo-returns
 * as a return with no original order (Companion\Returns). When a return has nothing else, that is the link's target.
 */
final class ReturnWriter implements Writer
{
    private const CHARGES_META = '_mirror_returned_charges';
    private const SOURCE_META = '_mirror_return_source';
    /** A credit's own lines (an accounting credit note's), which name no line of the order it is applied to. */
    private const CREDIT_LINES_META = '_mirror_credit_lines';

    public function __construct(private readonly Targets $targets, private readonly Returns $returns) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Return;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        $f = Values::of($desired);
        $orderIds = $this->targets->requireAll(Kind::Order, $f->strings('order_gids'));
        $noReceipt = $this->returns->noReceipt($desired->gid, $f->record('no_receipt'));
        if ($orderIds === [] && $noReceipt === null) {
            throw new SourceError("{$desired->gid} returns from no order.");
        }
        $request = $f->record('request');
        if ($request !== null) {
            $order = wc_get_order($this->targets->require(Kind::Order, $request->string('order_gid')));
            if (!$order instanceof WC_Order) {
                throw new UnresolvedDependency("{$request->string('order_gid')} is no longer a WooCommerce order.");
            }
            $this->returns->request($desired->gid, $order, $request);
        }
        $previous = $this->entryGids($desired->gid);
        $this->removeRefunds($desired->gid);
        $entries = $f->records('refunds');
        foreach ($entries as $entry) {
            $this->refund($desired->gid, $f, $entry);
        }
        foreach (array_diff($previous, array_map(static fn(Values $entry): string => $entry->string('gid'), $entries)) as $gone) {
            Returns::cancel($gone);
        }

        return $orderIds[0] ?? $noReceipt ?? throw new SourceError("{$desired->gid} returns from no order.");
    }

    /** The first sale order, or for a return with no sale at all, its return in wp-woo-returns. */
    #[\Override]
    public function exists(int $targetId): bool
    {
        return wc_get_order($targetId) instanceof WC_Order || Returns::exists($targetId);
    }

    /**
     * The return is gone at the source: its refunds are kept, marked deleted (nothing mirrored is deleted), and a return
     * with no refund of its own is kept as cancelled.
     */
    #[\Override]
    public function retire(Link $link): void
    {
        Returns::cancel($link->gid);
        foreach ($this->refundIds($link->gid) as $refundId) {
            $refund = wc_get_order($refundId);
            if ($refund instanceof WC_Order_Refund) {
                $refund->update_meta_data('_mirror_deleted', '1');
                $refund->save();
            }
        }
    }

    private function refund(string $gid, Values $f, Values $entry): void
    {
        $order = wc_get_order($this->targets->require(Kind::Order, $entry->string('order_gid')));
        if (!$order instanceof WC_Order) {
            throw new UnresolvedDependency("{$entry->string('order_gid')} is no longer a WooCommerce order.");
        }
        $status = $order->get_status();
        $moneyMirrored = $this->moneyAlreadyMirrored($order, $entry->strings('refund_gids'));
        $lineItemIds = OrderWriter::lineItemIds($order);
        $taxRates = self::taxRates($order);
        $lines = [];
        foreach ($entry->records('lines') as $line) {
            $lineGid = $line->nullableString('line_item_gid');
            $itemId = $lineGid === null ? null : ($lineItemIds[$lineGid] ?? null);
            if ($itemId === null) {
                continue;
            }
            $taxes = [];
            foreach ($line->records('taxes') as $tax) {
                $rate = $taxRates[$tax->string('title')] ?? null;
                if ($rate !== null) {
                    $taxes[$rate] = $moneyMirrored ? '0' : $tax->string('amount');
                }
            }
            $lines[$itemId] = [
                'qty' => $line->int('quantity'),
                'refund_total' => $moneyMirrored ? '0' : $line->string('subtotal'),
                'refund_tax' => $taxes,
            ];
        }
        $created = wc_create_refund([
            'order_id' => $order->get_id(),
            'amount' => $moneyMirrored ? '0' : $entry->string('amount'),
            'reason' => $entry->nullableString('note') ?? '',
            'line_items' => $lines,
            'refund_payment' => false,
            'restock_items' => false,
            'date_created' => $entry->nullableString('created_at'),
        ]);
        if (is_wp_error($created)) {
            throw new SourceError("Return {$entry->string('gid')}: " . $created->get_error_message());
        }
        $this->mark($created, $gid, $f, $entry, array_flip($lineItemIds));
        $this->targets->links->save(Kind::Refund, $entry->string('gid'), $created->get_id());
        $order = wc_get_order($order->get_id());
        if ($order instanceof WC_Order && $order->get_status() !== $status) {
            $order->set_status($status);
            $order->save();
        }
        $refund = wc_get_order($created->get_id());
        if ($order instanceof WC_Order && $refund instanceof WC_Order_Refund) {
            Returns::onOrder($order, $refund);
        }
    }

    /**
     * @param array<int, string> $lineGids order item id → its source line's identity
     */
    private function mark(WC_Order_Refund $refund, string $gid, Values $f, Values $entry, array $lineGids): void
    {
        $refund->update_meta_data(OrderWriter::RETURN_META, $gid);
        $refund->update_meta_data(Returns::ENTRY_META, $entry->string('gid'));
        if ($entry->strings('refund_gids') === []) {
            $refund->update_meta_data(Returns::EXCHANGED_META, '1');
        }
        $meta = new WcDataMeta($refund);
        $meta->set(self::SOURCE_META, array_filter([
            'name' => $f->nullableString('name'),
            'source_name' => $f->nullableString('source_name'),
            'location_id' => $f->nullableString('location_id'),
            'refunds' => $entry->strings('refund_gids'),
        ], static fn(mixed $value): bool => $value !== null && $value !== []));
        foreach ([self::CHARGES_META => 'charges', self::CREDIT_LINES_META => 'credit_lines'] as $key => $field) {
            $value = Read::array($entry->raw($field));
            if ($value !== []) {
                $meta->set($key, $value);
            }
        }
        $refund->save();
        foreach ($refund->get_items() as $item) {
            $refunded = Read::int($item->get_meta(OrderWriter::REFUNDED_ITEM_META));
            if (isset($lineGids[$refunded])) {
                $item->update_meta_data(OrderWriter::LINE_GID_META, $lineGids[$refunded]);
                $item->save();
            }
        }
    }

    /**
     * Whether a refund already mirrored on the sale order (from its own refunds) is the money this return
     * refunded.
     *
     * @param list<string> $refundGids
     */
    private function moneyAlreadyMirrored(WC_Order $order, array $refundGids): bool
    {
        foreach ($refundGids as $refundGid) {
            $refundId = $this->targets->links->targetId(Kind::Refund, $refundGid);
            $refund = $refundId === null ? null : wc_get_order($refundId);
            if ($refund instanceof WC_Order_Refund && $refund->get_parent_id() === $order->get_id() && $refund->get_meta(OrderWriter::RETURN_META) === '') {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int> each of the order's tax lines' title → its rate id */
    private static function taxRates(WC_Order $order): array
    {
        $rates = [];
        foreach ($order->get_items('tax') as $tax) {
            if ($tax instanceof WC_Order_Item_Tax) {
                $rates[$tax->get_label()] = $tax->get_rate_id();
            }
        }

        return $rates;
    }

    private function removeRefunds(string $gid): void
    {
        foreach ($this->refundIds($gid) as $refundId) {
            $refund = wc_get_order($refundId);
            if ($refund instanceof WC_Order_Refund) {
                $refund->delete(true);
            }
        }
    }

    /** @return list<string> the entries of return $gid that refunds were written for */
    private function entryGids(string $gid): array
    {
        $entries = [];
        foreach ($this->refundIds($gid) as $refundId) {
            $refund = wc_get_order($refundId);
            $entry = $refund instanceof WC_Order_Refund ? Read::filled($refund->get_meta(Returns::ENTRY_META)) : null;
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return list<int> the refunds written for return $gid */
    private function refundIds(string $gid): array
    {
        return array_map(static fn(\WC_Abstract_Order $refund): int => $refund->get_id(), OrdersByMeta::find(OrdersByMeta::REFUND, OrderWriter::RETURN_META, $gid));
    }
}
