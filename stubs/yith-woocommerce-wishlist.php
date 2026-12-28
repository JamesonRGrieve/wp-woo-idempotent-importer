<?php

// SPDX-License-Identifier: AGPL-3.0-or-later
//
// The classes of YITH WooCommerce Wishlist (4.22.0) the importer calls, for static analysis only.

declare(strict_types=1);

class YITH_WCWL_Wishlist extends WC_Data
{
    public function get_id(): int {}

    public function get_user_id(string $context = 'view'): int {}

    public function set_user_id(int $user_id): void {}

    public function set_is_default(int $is_default): void {}

    public function set_privacy(int $privacy): void {}

    public function has_product(int $product_id): bool {}

    /** @return object|false */
    public function add_product(int $product_id): object|false {}

    public function remove_product(int $product_id): bool {}

    public function save(): int {}
}

class YITH_WCWL_Wishlist_Item extends WC_Data
{
    /** @param bool $force_delete */
    public function delete($force_delete = false): bool {}
}

class YITH_WCWL_Wishlist_Factory
{
    public static function get_wishlist_item(int $item_id = 0): YITH_WCWL_Wishlist_Item|false {}

    public static function get_wishlist(int|string|false $wishlist_id = false, string $context = 'view'): YITH_WCWL_Wishlist|false {}

    public static function get_default_wishlist(int|string|false $id = false, string $context = 'read'): YITH_WCWL_Wishlist|false {}
}
