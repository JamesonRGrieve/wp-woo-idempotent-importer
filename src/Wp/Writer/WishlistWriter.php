<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Wp\Writer;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Plugin;
use IdempotentImporter\Store\Link;
use IdempotentImporter\Store\Sql;
use IdempotentImporter\Support\Read;
use IdempotentImporter\Wp\Meta\WpMeta;
use YITH_WCWL_Wishlist;
use YITH_WCWL_Wishlist_Factory;
use YITH_WCWL_Wishlist_Item;

/**
 * Wishlists → the customer's list in YITH WooCommerce Wishlist. That plugin's free version keeps one list per customer,
 * so all of a customer's source lists go into it. What came from which list is kept on the customer: a product leaves
 * the list when no source list has it any more, and one the customer added here stays.
 */
final class WishlistWriter implements Writer
{
    /** User meta: source list gid => the product ids it brought. */
    private const BROUGHT = '_mirror_wishlists';
    private const PRIVACY_PUBLIC = 0;
    private const PRIVACY_PRIVATE = 2;

    public function __construct(private readonly Targets $targets) {}

    #[\Override]
    public function kind(): Kind
    {
        return Kind::Wishlist;
    }

    #[\Override]
    public function write(Desired $desired, ?Link $existing): int
    {
        if (!self::active()) {
            throw new Unsupported('a wishlist; activate YITH WooCommerce Wishlist to keep it.');
        }
        $f = Values::of($desired);
        $userId = $this->targets->require(Kind::Customer, $f->string('customer_gid'));
        $products = [];
        foreach ($f->records('items') as $item) {
            $variant = $item->nullableString('variant_gid');
            $products[] = ($variant === null ? null : $this->targets->links->targetId(Kind::Variant, $variant))
                ?? $this->targets->require(Kind::Product, $item->string('product_gid'));
        }
        $list = YITH_WCWL_Wishlist_Factory::get_default_wishlist($userId);
        if (!$list instanceof YITH_WCWL_Wishlist) {
            // The plugin's own factory asks whether whoever is logged in has a default list, not the customer.
            $list = new YITH_WCWL_Wishlist();
            $list->set_user_id($userId);
            $list->set_is_default(1);
            $list->set_privacy($f->bool('public') ? self::PRIVACY_PUBLIC : self::PRIVACY_PRIVATE);
        }
        self::sync($list, $userId, $desired->gid, array_values(array_unique($products)));
        // The plugin remembers that a customer has no default list, and doesn't forget it when one is made.
        wp_cache_delete("wishlist-default-{$userId}", 'wishlists');

        return $list->get_id();
    }

    #[\Override]
    public function exists(int $targetId): bool
    {
        return self::list($targetId) !== null;
    }

    #[\Override]
    public function retire(Link $link): void
    {
        $list = self::list($link->targetId);
        if ($list !== null) {
            self::sync($list, $list->get_user_id(), $link->gid, []);
        }
    }

    /** @param list<int> $products */
    private static function sync(YITH_WCWL_Wishlist $list, int $userId, string $gid, array $products): void
    {
        $brought = self::brought($userId);
        $before = $brought[$gid] ?? [];
        unset($brought[$gid]);
        $others = array_merge(...array_values($brought));
        $ours = [];
        foreach ($products as $product) {
            // Already there and not from a source list: the customer's own.
            if (!$list->has_product($product) && self::stored($list, $product) === [] ? $list->add_product($product) !== false : in_array($product, [...$before, ...$others], true)) {
                $ours[] = $product;
            }
        }
        foreach (array_diff($before, $products, $others) as $gone) {
            if (!$list->remove_product($gone)) {
                foreach (self::stored($list, $gone) as $item) {
                    $item->delete();
                }
            }
        }
        $list->save();
        if ($ours !== []) {
            $brought[$gid] = $ours;
        }
        if ($brought === []) {
            WpMeta::user($userId)->delete(self::BROUGHT);
        } else {
            update_user_meta($userId, self::BROUGHT, $brought);
        }
    }

    /**
     * A product's entries in the list as the plugin's table has them. Its own functions leave out products that aren't
     * published: such an entry would be added again, never removed, and shown twice once the product is published.
     *
     * @return list<YITH_WCWL_Wishlist_Item>
     */
    private static function stored(YITH_WCWL_Wishlist $list, int $product): array
    {
        $db = Plugin::db();
        $ids = $db->get_col(Sql::prepare($db, 'SELECT ID FROM %i WHERE wishlist_id = %d AND prod_id = %d', $db->prefix . 'yith_wcwl', $list->get_id(), $product));
        $items = array_map(static fn(mixed $id): object|false => YITH_WCWL_Wishlist_Factory::get_wishlist_item(is_numeric($id) ? (int) $id : 0), $ids);

        return array_values(array_filter($items, static fn(object|false $item): bool => $item instanceof YITH_WCWL_Wishlist_Item));
    }

    /** @return array<string, list<int>> */
    private static function brought(int $userId): array
    {
        $brought = [];
        foreach (array_filter(Read::array(get_user_meta($userId, self::BROUGHT, true)), static fn(mixed $ids): bool => is_array($ids)) as $gid => $ids) {
            if (is_string($gid)) {
                $brought[$gid] = array_values(array_filter($ids, static fn(mixed $id): bool => is_int($id)));
            }
        }

        return $brought;
    }

    private static function list(int $id): ?YITH_WCWL_Wishlist
    {
        $list = self::active() && $id > 0 ? YITH_WCWL_Wishlist_Factory::get_wishlist($id) : false;

        return $list instanceof YITH_WCWL_Wishlist && $list->get_id() > 0 ? $list : null;
    }

    private static function active(): bool
    {
        return class_exists(YITH_WCWL_Wishlist_Factory::class);
    }
}
