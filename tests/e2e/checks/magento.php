<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * Magento's end-to-end checks (the shape is described at checks() in assert.php).
 */

use IdempotentImporter\Config\Settings;
use IdempotentImporter\Mapping\LegacyPaths;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Magento\MagentoAdapter;
use IdempotentImporter\Wp\Options;
use IdempotentImporter\Wp\Storefront;

return [
    // Magento, with its open carts, which a shop owner switches on.
    'configure' => static function (): void {
        selectSource(MagentoAdapter::ID);
        update_option(Settings::OPTION, [...Options::array(Settings::OPTION), 'kinds' => [...Settings::DEFAULTS['kinds'], Kind::Cart->value]], false);
    },

    'v1' => static function (): void {
        expect(get_option('woocommerce_weight_unit') === 'kg' && get_option('woocommerce_currency') === 'CAD', 'store settings: weight unit kgs → kg, currency');
        expect(get_option('timezone_string') === 'America/Vancouver', 'store timezone');

        $kettle = product('gid://magento/Product/11');
        expect($kettle instanceof WC_Product_Simple && $kettle->get_name() === 'Copper kettle', 'the kettle is a simple product');
        translated('gid://magento/Product/11', 'fr_CA', 'Bouilloire en cuivre');
        expect($kettle->get_regular_price() === '89.99' && $kettle->get_sale_price() === '79.99', 'price and special price → sale price');
        expect($kettle->get_sku() === 'MAG-KETTLE-1' && $kettle->get_stock_quantity() === 12, 'SKU and what the website\'s sources have');
        $levels = class_exists(WooStockLocations\Wp\StockLocations::class) ? WooStockLocations\Wp\StockLocations::levels($kettle) : null;
        expect($levels !== null ? $levels->levels === ['default' => 7, 'pier_9' => 5, 'showroom' => 2] : $kettle->get_meta('_mirror_location_stock') !== '', 'stock at each source, the one the website does not sell from included');
        expect($kettle->get_weight() === '1.4', 'weight in kilograms');
        expect($kettle->get_image_id() > 0 && count($kettle->get_gallery_image_ids()) === 1, 'base image featured, the other enabled image in the gallery');
        expect(wp_get_post_terms($kettle->get_id(), 'product_cat', ['fields' => 'names']) === ['Galley'], 'category (not the store root) → product category');
        expect(get_term_meta(target(Kind::Collection, 'gid://magento/Category/3'), 'thumbnail_id', true) !== '', 'category image');

        $jacket = product('gid://magento/Product/12');
        expect($jacket instanceof WC_Product_Variable && count($jacket->get_children()) === 2, 'the configurable jacket is variable with its 2 child products');
        $navyId = target(Kind::Variant, 'gid://magento/Variant/122');
        $navy = wc_get_product($navyId);
        expect($navy instanceof WC_Product_Variation && $navy->get_regular_price() === '159.5' && $navy->get_stock_quantity() === 0 && $navy->get_image_id() > 0, "the navy child's price, stock and image");
        $red = wc_get_product(target(Kind::Variant, 'gid://magento/Variant/121'));
        expect($red instanceof WC_Product_Variation && $red->get_regular_price() === '149' && $red->get_stock_quantity() === 4, "the red child's price and stock");
        expect(get_post_status(target(Kind::Product, 'gid://magento/Product/13')) === 'private', 'a disabled product is kept, private');
        $print = product('gid://magento/Product/14');
        expect($print->is_virtual() && $print->get_regular_price() === '15' && !$print->get_manage_stock(), 'a downloadable product is virtual, stock unmanaged');
        $set = product('gid://magento/Product/15');
        $bundle = class_exists(WooBundles\Wp\Bundles::class) ? WooBundles\Wp\Bundles::get($set) : null;
        expect(
            $bundle !== null ? count($bundle->items) === 2 && $bundle->items[1]->optional : $set->get_meta('_mirror_bundle') !== '',
            'a bundle is mirrored with its items (in wp-woo-bundles when active, else as meta)',
        );

        $order = order(Kind::Order, 'gid://magento/Order/501');
        expect($order->get_status() === 'completed' && $order->get_order_number() === '#000000501', 'complete → completed, Magento increment id kept');
        expect(money($order->get_total()) === '258.82' && money($order->get_total_tax()) === '12.33', "Magento's total and tax");
        expect(money($order->get_shipping_total()) === '12.00' && money($order->get_discount_total()) === '5.00', 'shipping and coupon discount');
        $lines = array_values($order->get_items());
        expect(count($lines) === 2, "the configurable product's parent and child lines are one line");
        expect($lines[1] instanceof WC_Order_Item_Product && $lines[1]->get_variation_id() === $navyId, 'the jacket line points at the navy variation');
        expect($lines[0] instanceof WC_Order_Item_Product && $lines[0]->get_product_id() === $kettle->get_id() && $lines[0]->get_variation_id() === 0, 'the kettle line points at the simple product');
        expect(count($order->get_coupon_codes()) === 1, 'the coupon code');
        expect($order->get_payment_method_title() === 'Check / Money order', 'payment method title');
        expect($order->get_customer_id() === user('gid://magento/Customer/41')->ID, 'linked to its customer');
        expect(count(wc_get_order_notes(['order_id' => $order->get_id()])) >= 2, 'shipment and comment notes');
        $parcels = $order->get_meta('_wc_shipment_tracking_items');
        $parcel = is_array($parcels) ? ($parcels[0] ?? null) : null;
        expect(is_array($parcels) && count($parcels) === 1 && is_array($parcel) && ($parcel['tracking_number'] ?? null) === 'LM987654321CA', 'the tracking number, where Advanced Shipment Tracking reads it');
        if (function_exists('ast_get_tracking_items')) {
            $shown = ast_get_tracking_items($order->get_id());
            expect(is_array($shown) && count($shown) === 1, 'and that plugin finds it');
        }
        expect(order(Kind::Order, 'gid://magento/Order/502')->get_status() === 'pending', 'new guest order → pending');
        expect(product('gid://magento/Product/11')->get_stock_quantity() === 12, "what the website's sources have; mirroring orders did not reduce it");

        $maeve = user('gid://magento/Customer/41');
        expect($maeve->user_login === 'magento-41' && $maeve->user_email === 'maeve@example.com', 'customer and lower-cased email');
        expect(get_user_meta($maeve->ID, 'billing_postcode', true) === 'V8W 1T3' && get_user_meta($maeve->ID, 'billing_state', true) === 'BC', 'default billing address, region code');
        $oskar = user('gid://magento/Customer/42');
        $wholesale = class_exists(WooB2bCompanies\Wp\Store::class) ? WooB2bCompanies\Wp\Store::find(WooB2bCompanies\Wp\Store::GROUP, 'gid://magento/CustomerGroup/2') : null;
        expect(
            $wholesale !== null ? get_user_meta($oskar->ID, 'wcb2b_group', true) === (string) $wholesale : get_user_meta($oskar->ID, '_mirror_b2b_group', true) !== '',
            'a customer group with its prices (in wp-woo-b2b-companies when active, else as meta)',
        );
        $lind = $wholesale !== null ? WooB2bCompanies\Wp\Store::find(WooB2bCompanies\Wp\Store::COMPANY, 'gid://magento/Company/5') : null;
        expect(
            $lind !== null ? in_array($oskar->ID, WooB2bCompanies\Wp\Store::company($lind)->buyers ?? [], true) : get_user_meta($oskar->ID, '_mirror_b2b_company', true) !== '',
            'a buyer of their company',
        );

        $welcome = new WC_Coupon('MAG-WELCOME5');
        expect($welcome->get_discount_type() === 'fixed_cart' && money($welcome->get_amount()) === '5.00' && money($welcome->get_minimum_amount()) === '50.00', 'cart fixed amount with a minimum subtotal');
        expect($welcome->get_usage_limit_per_user() === 1, 'once per customer');
        $fall = new WC_Coupon('MAG-FALL15');
        expect($fall->get_discount_type() === 'percent' && money($fall->get_amount()) === '15.00' && $fall->get_usage_limit() === 100, 'percentage per item, uses per coupon');
        expect((new WC_Coupon('MAG-SHIPFREE'))->get_free_shipping(), 'free shipping for the whole cart');
        expect(wc_get_coupon_id_by_code('MAG-JACKET20') === 0 && wc_get_coupon_id_by_code('MAG-SUMMER') === 0, 'an item-conditioned rule and an inactive rule are not mirrored');
        // A cart price rule without a coupon: a wp-woo-discount-rules rule, else it waits in the pending option.
        $outerwear = 'gid://magento/SalesRule/64';
        if (class_exists(WooDiscountRules\Wp\Rules::class)) {
            $ruleId = WooDiscountRules\Wp\Rules::find($outerwear . '#rule-0');
            $rule = $ruleId === null ? null : WooDiscountRules\Wp\Rules::get($ruleId);
            expect($rule !== null && $rule->name === 'Outerwear autumn sale' && $rule->value === 10.0 && $rule->code === null, 'a cart price rule without a coupon is a discount rule');
        } else {
            $pending = get_option(IdempotentImporter\Wp\Companion\DiscountRules::PENDING_OPTION, []);
            expect(is_array($pending) && isset($pending[$outerwear]), 'without wp-woo-discount-rules a cart price rule without a coupon waits in the pending option');
        }

        if (defined('CARTFLOWS_CA_CART_ABANDONMENT_TABLE')) {
            global $wpdb;
            assert($wpdb instanceof wpdb);
            $cart = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %d', "{$wpdb->prefix}cartflows_ca_cart_abandonment", target(Kind::Cart, 'gid://magento/Cart/71')), ARRAY_A);
            expect(is_array($cart) && $cart['email'] === 'maeve@example.com' && $cart['cart_total'] === '309.48' && $cart['order_status'] === 'lost' && $cart['unsubscribed'] === '1', 'an open cart is a lost one nobody is emailed about');
            do_action('cartflows_ca_update_order_status_action');
            expect((int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}cartflows_ca_email_history") === 0, "the plugin's own run plans no email for it");
        }

        expect(get_post_status(target(Kind::Page, 'gid://magento/CmsPage/2')) === 'publish', 'CMS page');
        expect(get_post_status(target(Kind::Page, 'gid://magento/CmsPage/3')) === 'draft', 'inactive CMS page → draft');

        $storefront = new Storefront(services()->settings(), services()->redirects(), services()->links());
        expect($storefront->target(LegacyPaths::normalise('/copper-kettle.html')) === get_permalink($kettle->get_id()), 'old product URL → product');
        expect($storefront->target(LegacyPaths::normalise('/outerwear/rain-jackets.html')) === get_term_link(target(Kind::Collection, 'gid://magento/Category/5')), 'old category URL → category');
        expect($storefront->target(LegacyPaths::normalise('/company/our-story')) === get_permalink(target(Kind::Page, 'gid://magento/CmsPage/2')), 'old CMS page URL → page');
    },
    'v2' => static function (): void {
        expect(product('gid://magento/Product/11')->get_regular_price() === '94.99', 'price updated');
        expect(services()->links()->targetId(Kind::Cart, 'gid://magento/Cart/71') === null, 'a cart that was ordered is gone');
        expect(services()->links()->targetId(Kind::Product, 'gid://magento/Product/13') === null, 'deleted product unlinked');
        expect(trashedProducts() === 7, 'deleted product trashed beside the earlier deletions');
        $set = product('gid://magento/Product/15');
        $composite = class_exists(WooCompositeProducts\Wp\Composites::class) ? WooCompositeProducts\Wp\Composites::get($set) : null;
        expect(
            $composite !== null ? count($composite->components) === 2 && count($composite->components[0]->options) === 2 && $composite->components[1]->optional : $set->get_meta('_mirror_composite') !== '',
            'a bundle that now offers a choice is a composite (in wp-woo-composite-products when active, else as meta)',
        );
        expect(!class_exists(WooBundles\Wp\Bundles::class) || WooBundles\Wp\Bundles::get($set) === null, 'and no longer a bundle');
        $refunded = order(Kind::Order, 'gid://magento/Order/501');
        expect($refunded->get_status() === 'completed' && count($refunded->get_refunds()) === 1 && money($refunded->get_total_refunded()) === '10.00', 'credit memo → partial refund');
        $new = order(Kind::Order, 'gid://magento/Order/503');
        expect($new->get_status() === 'processing' && $new->get_customer_id() === user('gid://magento/Customer/43')->ID, 'new processing order, linked to the new customer');
        expect(get_post_status(target(Kind::Page, 'gid://magento/CmsPage/4')) === 'publish', 'new CMS page');
    },
    'intact' => static function (): void {
        expect(product('gid://magento/Product/11')->get_status() === 'publish', 'the Magento kettle is still published');
        expect(order(Kind::Order, 'gid://magento/Order/501')->get_status() === 'completed', 'the Magento order is untouched');
    },
];
