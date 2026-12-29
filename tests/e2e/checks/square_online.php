<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * Square Online's end-to-end checks (the shape is described at checks() in assert.php).
 */

use IdempotentImporter\Mapping\LegacyPaths;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\SquareOnline\Mapping\OrderMapper;
use IdempotentImporter\Source\SquareOnline\SquareOnlineAdapter;
use IdempotentImporter\Wp\OrdersByMeta;
use IdempotentImporter\Wp\Storefront;
use IdempotentImporter\Wp\Writer\OrderWriter;

return [
    // Besides selecting Square: a checkout WooCommerce itself took and WooCommerce Square pushed to Square.
    'configure' => static function (): void {
        selectSource(SquareOnlineAdapter::ID);
        $original = new WC_Order();
        $original->set_total('47.25');
        $original->update_meta_data(OrderMapper::WOOCOMMERCE_SQUARE_ORDER_META[0], 'ORDER_6');
        $original->save();
    },
    'v1' => static function (): void {
        $mug = product('gid://square_online/Item/ITEM_MUG');
        expect($mug instanceof WC_Product_Simple && $mug->get_name() === 'Ocean mug', 'the mug is a simple product');
        expect($mug->get_regular_price() === '32' && $mug->get_sku() === 'PP-MUG-OCEAN' && $mug->get_stock_quantity() === 4, 'price, SKU and main-location stock');
        $levels = class_exists(WooStockLocations\Wp\StockLocations::class) ? WooStockLocations\Wp\StockLocations::levels($mug) : null;
        expect(
            $levels !== null ? $levels->levels === ['locmain1' => 4, 'locmarket2' => 6] : $mug->get_meta('_mirror_location_stock') !== '',
            'stock at each Square location (in wp-woo-stock-locations when active, else as meta)',
        );
        expect($mug->get_global_unique_id() === '0629104150021', 'UPC → GTIN');
        expect($mug->get_image_id() > 0 && count($mug->get_gallery_image_ids()) === 1, 'images in order: featured + gallery');
        expect(wp_get_post_terms($mug->get_id(), 'product_cat', ['fields' => 'names']) === ['Mugs'], 'category → product category');
        expect($mug->get_meta('_mirror_square_product_type') === 'REGULAR', 'Square product type mirrored as meta');
        if (class_exists(WooProductOptions\Wp\ProductOptions::class)) {
            $options = WooProductOptions\Wp\ProductOptions::get($mug)->options ?? [];
            expect(count($options) === 1 && $options[0]->label === 'Gift wrap' && $options[0]->choices[0]->label === 'Paper' && $options[0]->choices[0]->price === 3.0, 'modifier list → a product option with its price');
        } else {
            expect($mug->get_meta('_mirror_product_options') !== '', 'without wp-woo-product-options its options are kept as meta');
        }
        expect(get_term_meta(target(Kind::Collection, 'gid://square_online/Category/CAT_MUGS'), 'thumbnail_id', true) !== '', 'category image');

        $apron = product('gid://square_online/Item/ITEM_APRON');
        expect($apron instanceof WC_Product_Variable && count($apron->get_children()) === 2, 'the apron is variable with 2 variations');
        $charcoal = target(Kind::Variant, 'gid://square_online/ItemVariation/VAR_APRON_CHAR');
        $charcoalVariation = wc_get_product($charcoal);
        expect($charcoalVariation instanceof WC_Product_Variation && $charcoalVariation->get_regular_price() === '48', "the main location's price override");
        expect($charcoalVariation instanceof WC_Product_Variation && $charcoalVariation->get_stock_quantity() === 0, 'sold out at the main location → no stock');
        expect(get_post_status(target(Kind::Product, 'gid://square_online/Item/ITEM_SAMPLE')) === 'private', 'an archived item is kept, private');
        expect(services()->links()->targetId(Kind::Product, 'gid://square_online/Item/ITEM_GIFT') === null, 'the gift card is not mirrored');

        $order = order(Kind::Order, 'gid://square_online/Order/ORDER_1');
        expect($order->get_status() === 'completed' && $order->get_order_number() === '#ORDER_1', 'order 1 completed, Square id kept as its number');
        expect(money($order->get_total()) === '123.06' && money($order->get_total_tax()) === '5.86', "Square's total and tax");
        expect(money($order->get_shipping_total()) === '10.00' && money($order->get_discount_total()) === '4.80', 'shipping service charge and discount');
        $lines = array_values($order->get_items());
        expect(count($lines) === 2 && $lines[1] instanceof WC_Order_Item_Product && $lines[1]->get_variation_id() === $charcoal, 'the apron line points at its variation');
        expect($order->get_customer_id() === user('gid://square_online/Customer/CUST_ADA')->ID, 'linked to its customer');
        expect(count(wc_get_order_notes(['order_id' => $order->get_id()])) >= 1, 'fulfillment note');
        expect(order(Kind::Order, 'gid://square_online/Order/ORDER_2')->get_status() === 'pending', 'open unpaid order → pending');
        expect(product('gid://square_online/Item/ITEM_MUG')->get_stock_quantity() === 4, 'mirroring orders did not reduce stock');

        $ada = user('gid://square_online/Customer/CUST_ADA');
        expect($ada->user_email === 'ada@example.com' && get_user_meta($ada->ID, 'billing_postcode', true) === 'T5J 1A1', 'customer, email and address');

        expect(get_post_status(target(Kind::Policy, 'gid://square_online/ReturnPolicy/LOCMAIN1')) === 'publish', 'return policy page');
        expect(get_option('timezone_string') === 'America/Edmonton', "the main location's timezone");
        $storefront = new Storefront(services()->settings(), services()->redirects(), services()->links());
        expect($storefront->target(LegacyPaths::normalise('/product/ocean-mug/ITEM_MUG/')) === get_permalink($mug->get_id()), 'old Square Online product URL → product');

        // A pricing rule (an automatic discount): a wp-woo-discount-rules rule, else it waits in the pending option.
        $pricingRule = 'gid://square_online/PricingRule/RULE_TWO_OFF';
        if (class_exists(WooDiscountRules\Wp\Rules::class)) {
            $ruleId = WooDiscountRules\Wp\Rules::find($pricingRule . '#rule-0');
            $rule = $ruleId === null ? null : WooDiscountRules\Wp\Rules::get($ruleId);
            expect($rule !== null && $rule->value === 10.0 && $rule->code === null && $rule->name === 'Mugs and aprons, 10% off two', 'a pricing rule is a discount rule with no code');
        } else {
            $pending = get_option(IdempotentImporter\Wp\Companion\DiscountRules::PENDING_OPTION, []);
            expect(is_array($pending) && isset($pending[$pricingRule]), 'without wp-woo-discount-rules a pricing rule waits in the pending option');
        }

        customerGroup(user('gid://square_online/Customer/CUST_BOB'), 'gid://square_online/CustomerGroup/GRP_TRADE', 'Trade');

        if (class_exists(WooSellingPlans\Wp\Plans::class)) {
            $plan = WooSellingPlans\Wp\Plans::get(target(Kind::SellingPlan, 'gid://square_online/SubscriptionPlanVariation/PLANVAR_MONTH'));
            expect($plan !== null && $plan->enabled && $plan->discount === 15.0 && in_array($mug->get_id(), $plan->productIds, true) && count($plan->productIds) === 2, "a plan variation is a selling plan on its items and its categories' items");
            $quarter = WooSellingPlans\Wp\Plans::get(target(Kind::SellingPlan, 'gid://square_online/SubscriptionPlanVariation/PLANVAR_QUARTER'));
            expect($quarter !== null && !$quarter->enabled && $quarter->trialDays === 14 && $quarter->maxCycles === 4 && $quarter->fixedPrice === 25.0, 'a plan disabled at the main location is kept, not offered');
            $contract = WooSellingPlans\Wp\Contracts::get(target(Kind::Subscription, 'gid://square_online/Subscription/SUB_ADA'));
            expect($contract !== null && $contract->held && $contract->customerId === $ada->ID && $contract->total() === 54.4, 'a subscription Square still bills is on hold here');
            expect($contract !== null && !$contract->due(new DateTimeImmutable('+10 years')), 'and never bills while it is');
            $old = WooSellingPlans\Wp\Contracts::get(target(Kind::Subscription, 'gid://square_online/Subscription/SUB_OLD'));
            expect($old !== null && $old->status === WooSellingPlans\ContractStatus::Cancelled, 'a cancelled subscription is history');
        }
    },
    'v2' => static function (): void {
        expect(product('gid://square_online/Item/ITEM_MUG')->get_regular_price() === '34', 'price updated');
        expect(services()->links()->targetId(Kind::Product, 'gid://square_online/Item/ITEM_SAMPLE') === null, 'deleted item unlinked');
        // A new pricing rule: buy X get Y, for the customers of one group.
        if (class_exists(WooDiscountRules\Wp\Rules::class)) {
            $ruleId = WooDiscountRules\Wp\Rules::find('gid://square_online/PricingRule/RULE_TRADE_MUG#rule-0');
            $rule = $ruleId === null ? null : WooDiscountRules\Wp\Rules::get($ruleId);
            $trade = 'gid://square_online/CustomerGroup/GRP_TRADE';
            expect($rule !== null && $rule->effect === WooDiscountRules\Effect::BuyXGetY && $rule->buy === 2 && $rule->get === 1 && $rule->value === 50.0 && count($rule->getCategories) === 1, 'buy two aprons, get a mug at half price');
            expect($rule !== null && $rule->segments === [$trade] && WooDiscountRules\Wp\Rules::segments(user('gid://square_online/Customer/CUST_BOB')->ID) === [$trade], 'only for the group, whose member can have it');
            $happyId = WooDiscountRules\Wp\Rules::find('gid://square_online/PricingRule/RULE_HAPPY_HOUR#rule-0');
            $happy = $happyId === null ? null : WooDiscountRules\Wp\Rules::get($happyId);
            expect($happy !== null && array_map(static fn(WooDiscountRules\WeekTime $time): string => $time->format(), $happy->times) === ['thu 17:00-19:00', 'fri 17:00-19:00'], 'a time period is times of the week');
        }
        expect(trashedProducts() === 3, 'deleted item trashed beside the earlier Shopify and Etsy deletions');
        $refunded = order(Kind::Order, 'gid://square_online/Order/ORDER_1');
        $own = array_values(array_filter($refunded->get_refunds(), static fn(WC_Order_Refund $refund): bool => $refund->get_meta(OrderWriter::RETURN_META) === ''));
        expect(count($own) === 1 && money($own[0]->get_amount()) === '10.00', 'partial refund mirrored');
        $new = order(Kind::Order, 'gid://square_online/Order/ORDER_3');
        expect($new->get_status() === 'processing' && $new->get_customer_id() === user('gid://square_online/Customer/CUST_GRACE')->ID, 'new paid order → processing, linked to the new customer');

        $returns = array_values(array_filter($refunded->get_refunds(), static fn(WC_Order_Refund $refund): bool => $refund->get_meta(OrderWriter::RETURN_META) !== ''));
        expect(count($refunded->get_refunds()) === 3 && money($refunded->get_total_refunded()) === '88.96', "the return and the exchange's return are refunds on the sale, beside its own refund");
        expect($refunded->get_status() === 'completed', 'the sale keeps its own status');
        $mugLine = array_values($refunded->get_items())[0];
        expect($refunded->get_qty_refunded_for_item($mugLine->get_id()) === -1, 'the returned mug is a refunded line of the sale');
        if (class_exists(\WooReturns\Wp\Returns::class)) {
            $kept = array_values(\WooReturns\Wp\Returns::forOrder($refunded->get_id()));
            expect(count($kept) === 2 && $kept[0]->status->value === 'completed' && !$kept[0]->items[0]->restock, 'both returns are kept in wp-woo-returns, restocking nothing');
            expect(in_array($mugLine->get_id(), array_map(static fn(\WooReturns\ReturnItem $item): ?int => $item->orderItemId, array_merge(...array_map(static fn(\WooReturns\ReturnRequest $return): array => $return->items, $kept))), true), 'on the line that came back');
        }
        expect(count($returns) === 2 && services()->links()->targetId(Kind::Order, 'gid://square_online/Order/ORDER_4') === null, 'the return-only order is no order of its own');
        expect(product('gid://square_online/Item/ITEM_MUG')->get_stock_quantity() === 4, 'returns restocked nothing (Square keeps stock)');
        // ORDER_7, a no-receipt return: a return with no original order in wp-woo-returns, else kept until it's active.
        $noReceiptGid = 'gid://square_online/Return/ORDER_7';
        if (class_exists(WooReturns\Wp\Returns::class)) {
            $id = WooReturns\Wp\Returns::find($noReceiptGid);
            $noReceipt = $id === null ? null : WooReturns\Wp\Returns::get($id);
            expect($noReceipt !== null && $noReceipt->orderId === null && $noReceipt->refundTotal === '37' && $noReceipt->currency === 'CAD', 'a no-receipt return is a return with no original order, with its refund total');
            expect(
                $noReceipt !== null && $noReceipt->items[0]->productId === product('gid://square_online/Item/ITEM_MUG')->get_id() && $noReceipt->items[1]->productId === null && $noReceipt->items[1]->name === 'Custom amount',
                'its mug names the mirrored product; its custom amount only its name',
            );
            expect($noReceipt !== null && !$noReceipt->items[0]->restock && services()->links()->targetId(Kind::Return, $noReceiptGid) === $id, 'nothing restocked; the return links to it');
            expect(WooReturns\Wp\Returns::forOrder(0) === [] && !isset(WooReturns\Wp\Returns::forOrder($refunded->get_id())[$id]), 'it is counted against no order');
        } else {
            $pending = get_option(IdempotentImporter\Wp\Companion\Returns::PENDING_OPTION, []);
            expect(is_array($pending) && isset($pending[$noReceiptGid]) && services()->links()->targetId(Kind::Return, $noReceiptGid) === null, 'without wp-woo-returns a no-receipt return waits in the pending option, unmirrored');
        }
        $exchange = order(Kind::Order, 'gid://square_online/Order/ORDER_5');
        expect(money($exchange->get_total()) === '33.60' && $exchange->get_meta('_mirror_exchange_credit') === '45.36', "the exchange sells its new mug, the returned apron's credit kept as meta");
        expect(services()->links()->targetId(Kind::Order, 'gid://square_online/Order/ORDER_6') === null, 'the order WooCommerce Square pushed is not mirrored back');
        $originals = OrdersByMeta::find(OrdersByMeta::ORDER, OrderMapper::WOOCOMMERCE_SQUARE_ORDER_META[0], 'ORDER_6');
        expect(count($originals) === 1 && money($originals[0]->get_total()) === '47.25', 'and its WooCommerce original is untouched');
    },
    'intact' => static function (): void {
        expect(product('gid://square_online/Item/ITEM_MUG')->get_status() === 'publish', 'the Square mug is still published');
        expect(order(Kind::Order, 'gid://square_online/Order/ORDER_1')->get_status() === 'completed', 'the Square order is untouched');
        expect(count(order(Kind::Order, 'gid://square_online/Order/ORDER_1')->get_refunds()) === 3, 'with its refunds and returns');
    },
];
