<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Store\Sql;
use IdempotentImporter\Support\Read;
use WC_Product;
use wpdb;

/**
 * Open carts → the report of Cart Abandonment Recovery (CartFlows). Nobody is ever emailed about one: the customer left
 * it in another shop. That plugin only writes to carts it has as abandoned and not unsubscribed, so a copy is lost
 * and unsubscribed. Once an order here recovers it, it is the shop's own and is left alone.
 */
final class AbandonedCartWriter implements Writer
{
    /** That plugin's table, after WordPress's prefix, and the constant it names it with. */
    private const TABLE = 'cartflows_ca_cart_abandonment';
    private const TABLE_CONSTANT = 'CARTFLOWS_CA_CART_ABANDONMENT_TABLE';
    private const LOST = 'lost';

    public function __construct(private readonly Targets $targets, private readonly wpdb $db) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Cart;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        if (!self::active()) {
            throw new Unsupported('an abandoned cart; activate Cart Abandonment Recovery to keep it.');
        }
        $f = Values::of($desired);
        $currency = $f->nullableString('currency');
        if ($currency !== null && $currency !== get_woocommerce_currency()) {
            throw new Unsupported("an abandoned cart in {$currency}: Cart Abandonment Recovery keeps no currency.");
        }
        // The gid's hash: the plugin takes lowercase letters and digits only.
        $session = md5($desired->gid);
        $row = $this->row('session_id', $session);
        if ($row !== null && $row['status'] !== self::LOST) {
            return $row['id'];
        }
        $contents = $this->contents($desired->gid, $f);
        $total = array_sum(array_column($contents, 'line_total'));
        if ($total <= 0) {
            throw new Unsupported('an abandoned cart worth nothing: Cart Abandonment Recovery deletes those.');
        }
        $values = [
            'checkout_id' => max(0, wc_get_page_id('checkout')),
            'email' => $f->string('email'),
            'cart_contents' => serialize($contents),
            'cart_total' => wc_format_decimal($total, 2),
            'session_id' => $session,
            'other_fields' => serialize([
                'wcf_first_name' => $f->string('first_name'),
                'wcf_last_name' => $f->string('last_name'),
                'wcf_phone_number' => $f->string('phone'),
            ]),
            'order_status' => self::LOST,
            'unsubscribed' => 1,
            'time' => get_date_from_gmt(gmdate('Y-m-d H:i:s', (int) strtotime($f->string('updated_at')))),
        ];
        $table = $this->db->prefix . self::TABLE;
        $written = $row === null ? $this->db->insert($table, $values) : $this->db->update($table, $values, ['id' => $row['id']]);
        if ($written === false) {
            throw new SourceError("{$desired->gid}: Cart Abandonment Recovery's table refused the cart: {$this->db->last_error}");
        }

        return $row['id'] ?? $this->db->insert_id;
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return self::active() && $this->row('id', (string) $targetId) !== null;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        if (self::active()) {
            $this->db->delete($this->db->prefix . self::TABLE, ['id' => $link->targetId, 'order_status' => self::LOST]);
        }
    }

    /** @return array<string, array{product_id: int, variation_id: int, variation: array{}, quantity: int, line_subtotal: float, line_total: float, line_tax: int}> the lines, as WooCommerce's cart has them */
    private function contents(string $gid, Values $f): array
    {
        $contents = [];
        foreach ($f->records('lines') as $index => $line) {
            $variant = $line->nullableString('variant_gid');
            $source = $line->nullableString('product_gid');
            $sku = $line->nullableString('sku');
            $product = wc_get_product(
                ($variant === null ? null : $this->targets->links->targetId(Kind::Variant, $variant))
                ?? ($source === null ? null : $this->targets->links->targetId(Kind::Product, $source))
                ?? ($sku === null ? 0 : wc_get_product_id_by_sku($sku)),
            );
            if (!$product instanceof WC_Product) {
                $this->targets->log->warning("{$gid}: the cart's product " . ($sku ?? $source ?? 'without a SKU') . " isn't in this shop; the copy is without it.");
                continue;
            }
            $quantity = $line->int('quantity');
            $total = (float) $quantity * (float) $line->string('unit_price');
            $contents[md5("{$gid}:{$index}")] = [
                'product_id' => $product->get_parent_id() === 0 ? $product->get_id() : $product->get_parent_id(),
                'variation_id' => $product->get_parent_id() === 0 ? 0 : $product->get_id(),
                'variation' => [],
                'quantity' => $quantity,
                'line_subtotal' => $total,
                'line_total' => $total,
                'line_tax' => 0,
            ];
        }
        if ($contents === []) {
            throw new Unsupported('an abandoned cart with none of its products in this shop.');
        }

        return $contents;
    }

    /** @return array{id: int, status: string}|null */
    private function row(string $column, string $value): ?array
    {
        $row = Sql::rows($this->db, 'SELECT id, order_status FROM %i WHERE %i = %s LIMIT 1', $this->db->prefix . self::TABLE, $column, $value)[0] ?? [];
        $id = Read::int($row['id'] ?? null);
        $status = $row['order_status'] ?? null;

        return $id === 0 || $status === null ? null : ['id' => $id, 'status' => $status];
    }

    private static function active(): bool
    {
        return defined(self::TABLE_CONSTANT);
    }
}
