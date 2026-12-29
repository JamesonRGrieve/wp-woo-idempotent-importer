<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\SellingPlanContract;
use IdempotentImporter\Mapping\SubscriptionContract;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\SourceError;
use IdempotentImporter\Source\SquareOnline\Mapping\CategoryMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\CustomerMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\DiscountMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\Fields;
use IdempotentImporter\Source\SquareOnline\Mapping\ItemMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\OrderMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\PlanMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\ReturnMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\ShopMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\SubscriptionMapper;
use IdempotentImporter\Source\SquareOnline\Mapping\TimePeriod;
use IdempotentImporter\Source\SquareOnline\SquareOnlineReader;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;

final class SquareOnlineMapperTest extends TestCase
{
    public function testShop(): void
    {
        $shop = Values::of((new ShopMapper())->map($this->reader('v1')->shop()));

        self::assertSame('Prairie Pottery', $shop->string('name'));
        self::assertSame('CAD', $shop->string('currency'));
        self::assertSame('hello@prairiepottery.example', $shop->nullableString('email'), "the main location's business email");
        self::assertSame('America/Edmonton', $shop->nullableString('timezone'));
        self::assertNull($shop->nullableString('weight_unit'), 'Square has no store weight unit, so WooCommerce keeps its own');
        self::assertSame(
            ['address_1' => '10 Jasper Ave', 'address_2' => 'Unit 4', 'city' => 'Edmonton', 'state' => 'AB', 'postcode' => 'T5J 0N3', 'country' => 'CA'],
            $shop->record('address')?->all(),
        );
        [$policy] = $shop->records('policies');
        self::assertSame('gid://square_online/ReturnPolicy/LOCMAIN1', $policy->string('gid'));
        self::assertSame("<p>Returns are accepted within 30 days.</p>\n<p>Items must be unused.</p>", $policy->string('content_html'));
        self::assertSame('prairiepottery.square.site', $shop->records('sites')[0]->nullableString('domain'), 'sites are mirrored as meta');
    }

    public function testCategories(): void
    {
        [$mugs, $linen] = $this->mapAll('v1', Kind::Collection, new CategoryMapper());

        self::assertSame('Mugs', $mugs->string('name'));
        self::assertSame('mugs', $mugs->string('slug'), 'the Square Online permalink');
        self::assertSame(['url' => 'http://square_online-fake:8080/img/img_cat_mugs.png', 'alt' => 'A row of mugs'], $mugs->record('image')?->all());
        self::assertSame(['title' => 'Mugs | Prairie Pottery', 'description' => null], $mugs->seo());
        self::assertSame('kitchen-linen', $linen->string('slug'));
        self::assertNull($linen->record('image'));
        self::assertSame('REGULAR_CATEGORY', $linen->nullableString('category_type'));
    }

    public function testItems(): void
    {
        $nodes = $this->nodes('v1', Kind::Product);
        $mapper = new ItemMapper(false);
        $mugDesired = $mapper->map($nodes[0]) ?? self::fail('the mug maps');
        $mug = Values::of($mugDesired);
        $apron = Values::of($mapper->map($nodes[1]) ?? self::fail('the apron maps'));
        $sample = Values::of($mapper->map($nodes[2]) ?? self::fail('the sample maps'));

        self::assertSame('Ocean mug', $mug->string('title'));
        self::assertSame('ocean-mug', $mug->string('slug'));
        self::assertSame('<p>Wheel-thrown stoneware.</p><p>Dishwasher safe.</p>', $mug->string('description_html'), 'Square keeps the description as HTML');
        self::assertSame('publish', $mug->string('status'));
        self::assertNull($mug->nullableString('created_at'), 'Square has no creation time for a catalog object');
        self::assertSame(['gid://square_online/Category/CAT_MUGS'], $mug->strings('collections'));
        self::assertSame(
            [['url' => 'http://square_online-fake:8080/img/img_mug_1.png', 'alt' => 'Ocean mug from above'], ['url' => 'http://square_online-fake:8080/img/img_mug_2.png', 'alt' => null]],
            $mug->raw('images'),
        );
        self::assertSame(['/product/ocean-mug/item_mug'], $mugDesired->legacyPaths, 'the old Square Online product URL redirects (paths are matched normalised)');
        self::assertTrue($mug->bool('simple'));
        $variant = $mug->records('variants')[0];
        self::assertSame('gid://square_online/ItemVariation/VAR_MUG', $variant->string('gid'));
        self::assertSame('PP-MUG-OCEAN', $variant->nullableString('sku'));
        self::assertSame('0629104150021', $variant->nullableString('gtin'));
        self::assertSame('32', $variant->string('regular_price'));
        self::assertTrue($variant->bool('manage_stock'));
        self::assertSame(4, $variant->nullableInt('stock_quantity'));
        self::assertSame([
            ['key' => 'locmain1', 'name' => 'Prairie Pottery Online', 'quantity' => 4, 'sellable' => true],
            ['key' => 'locmarket2', 'name' => 'Farmers market stall', 'quantity' => 6, 'sellable' => false],
        ], $variant->raw('location_stock'), 'stock at every location; only the main one sells online');
        self::assertSame('REGULAR', $mug->nullableString('square_product_type'), 'not the "product_type" the writer turns into an attribute');

        self::assertFalse($apron->bool('simple'));
        self::assertSame([['name' => 'Colour', 'position' => 1, 'values' => ['Natural', 'Charcoal']]], $apron->raw('attributes'));
        [$natural, $charcoal] = $apron->records('variants');
        self::assertSame(['Colour' => 'Natural'], $natural->stringMap('options'));
        self::assertSame('45', $natural->string('regular_price'));
        self::assertSame(3, $natural->nullableInt('stock_quantity'));
        self::assertNull($natural->raw('location_stock'), 'stock only at the main location needs no locations');
        self::assertSame('48', $charcoal->string('regular_price'), "the main location's price override wins");
        self::assertSame(0, $charcoal->nullableInt('stock_quantity'), 'sold out at the main location counts as zero');
        self::assertSame('http://square_online-fake:8080/img/img_apron_char.png', $charcoal->nullableString('image'));

        self::assertSame('private', $sample->string('status'), 'an archived item is kept, hidden');
        self::assertFalse($sample->records('variants')[0]->bool('manage_stock'));
        self::assertNull($sample->records('variants')[0]->nullableInt('stock_quantity'));
        self::assertNull($sample->records('variants')[0]->nullableString('sku'));
    }

    public function testGiftCardsAreNotProducts(): void
    {
        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage('GIFT_CARD');
        (new ItemMapper(false))->map($this->nodes('v1', Kind::Product)[3]);
    }

    public function testAnItemWithoutASkuWarnsOrGetsAGeneratedOne(): void
    {
        $sample = $this->nodes('v1', Kind::Product)[2];

        self::assertSame(['"Glaze sample" has 1 variant(s) without a SKU; WooCommerce Square needs one on each.'], (new ItemMapper(false))->map($sample)?->warnings);
        self::assertSame('square-VAR_SAMPLE', Values::of((new ItemMapper(true))->map($sample) ?? self::fail('maps'))->records('variants')[0]->nullableString('sku'));
    }

    public function testPriceChangesAndDeletedItems(): void
    {
        $mapper = new ItemMapper(false);
        [$mug] = $this->mapAll('v2', Kind::Product, $mapper, 1);
        self::assertSame('34', $mug->records('variants')[0]->string('regular_price'));

        $changed = $this->reader('v2')->page(Kind::Product, null, new DateTimeImmutable('2026-09-05T00:00:00Z'), '')->nodes;
        self::assertSame('gid://square_online/Item/ITEM_SAMPLE', $changed[1]->id());
        self::assertNull($mapper->map($changed[1]), 'a deleted item maps to nothing, so its copy is retired, never re-created');
    }

    public function testModifierLists(): void
    {
        $cad = static fn(int $amount): array => ['amount' => $amount, 'currency' => 'CAD'];
        /** @param array<string, mixed> $data */
        $modifier = static fn(string $id, array $data): array => ['type' => 'MODIFIER', 'id' => $id, 'modifier_data' => $data];
        /** @param array<string, mixed> $data */
        $list = static fn(string $id, array $data): array => ['type' => 'MODIFIER_LIST', 'id' => $id, 'modifier_list_data' => $data];
        $mug = $this->nodes('v1', Kind::Product)[0];
        $main = $mug->string('main_location_id');
        $mapped = (new ItemMapper(false))->map(new Node([
            ...$mug->raw(),
            'item_data' => [...$mug->requiredChild('item_data')->raw(), 'modifier_list_info' => [
                ['modifier_list_id' => 'ML_EXTRAS', 'ordinal' => 2, 'min_selected_modifiers' => 2, 'max_selected_modifiers' => 0, 'modifier_overrides' => [['modifier_id' => 'M_LID', 'hidden_online_override' => 'NO'], ['modifier_id' => 'M_BOX', 'hidden_online_override' => 'YES']]],
                ['modifier_list_id' => 'ML_GLAZE', 'ordinal' => 1, 'min_selected_modifiers' => -1, 'max_selected_modifiers' => -1],
                ['modifier_list_id' => 'ML_NAME', 'ordinal' => 3],
                ['modifier_list_id' => 'ML_OFF', 'enabled' => false],
                ['modifier_list_id' => 'ML_DELETED'],
            ]],
            'modifier_list_objects' => [
                $list('ML_GLAZE', ['name' => 'Glaze', 'selection_type' => 'SINGLE', 'modifiers' => [
                    $modifier('M_GREEN', ['name' => 'Green', 'ordinal' => 2, 'price_money' => $cad(100), 'location_overrides' => [['location_id' => $main, 'price_money' => $cad(150)]]]),
                    $modifier('M_BLUE', ['name' => 'Blue', 'ordinal' => 1]),
                    $modifier('M_RED', ['name' => 'Red', 'ordinal' => 3, 'location_overrides' => [['location_id' => $main, 'sold_out' => true]]]),
                ]]),
                $list('ML_EXTRAS', ['name' => 'Extras', 'allow_quantities' => true, 'modifiers' => [
                    $modifier('M_LID', ['name' => 'Lid', 'hidden_online' => true, 'price_money' => $cad(400)]),
                    $modifier('M_BOX', ['name' => 'Box']),
                ]]),
                $list('ML_NAME', ['name' => 'Name on the mug', 'modifier_type' => 'TEXT', 'max_length' => 20, 'text_required' => true]),
                $list('ML_OFF', ['name' => 'Off', 'modifier_type' => 'TEXT']),
            ],
        ], $mug->id()));
        self::assertNotNull($mapped);

        self::assertSame([
            ['Glaze', 'choice', false, '0', 'flat', null, ['Blue 0 flat', 'Green 1.5 flat']],
            ['Extras', 'checkboxes', true, '0', 'flat', null, ['Lid 4 flat']],
            ['Name on the mug', 'text', true, '0', 'flat', 20, []],
        ], self::options($mapped));
        self::assertSame([
            '"Ocean mug": Square limits how many "Extras" a buyer picks (at least 2, at most any number); WooCommerce lets them pick any number.',
            '"Ocean mug": Square lets a buyer pick the same "Extras" several times; WooCommerce lets them pick it once.',
        ], array_slice($mapped->warnings, -2));
    }

    /** @return list<array{string, string, bool, string, string, ?int, list<string>}> each option: label, type, required, price, price type, longest text, choices */
    private static function options(Desired $product): array
    {
        return array_map(static fn(Values $option): array => [
            $option->string('label'),
            $option->string('type'),
            $option->bool('required'),
            $option->string('price'),
            $option->string('price_type'),
            $option->nullableInt('max_length'),
            array_map(static fn(Values $choice): string => "{$choice->string('label')} {$choice->string('price')} {$choice->string('price_type')}", $option->records('choices')),
        ], Values::of($product)->records('product_options'));
    }

    public function testTheOnlyGroupOfACustomerIsTheirs(): void
    {
        $bob = $this->nodes('v1', Kind::Customer)[1];
        $mapped = Values::of((new CustomerMapper())->map($bob));
        self::assertSame(['gid://square_online/CustomerGroup/GRP_TRADE', 'Trade'], [$mapped->record('b2b_group')?->string('gid'), $mapped->record('b2b_group')?->string('name')]);

        $both = Values::of((new CustomerMapper())->map(new Node([...$bob->raw(), 'groups' => [['id' => 'GRP_TRADE', 'name' => 'Trade'], ['id' => 'GRP_CLUB', 'name' => 'Club']]], $bob->id())));
        self::assertNull($both->record('b2b_group'), 'which of several is theirs is not guessed');
        self::assertSame(['Club', 'Trade'], $both->raw('group_names'));
    }

    public function testCustomers(): void
    {
        [$ada, $bob] = $this->mapAll('v1', Kind::Customer, new CustomerMapper());

        self::assertSame('square-CUST_ADA', $ada->string('username'));
        self::assertSame('ada@example.com', $ada->nullableString('email'));
        self::assertSame('2026-09-01T09:00:00Z', $ada->nullableString('created_at'));
        self::assertSame('Prefers email', $ada->nullableString('note'));
        self::assertSame([
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'company' => 'Analytical Engines', 'address_1' => '1 Main St', 'city' => 'Edmonton',
            'state' => 'AB', 'postcode' => 'T5J 1A1', 'country' => 'CA', 'phone' => '+1 780-555-0111',
        ], $ada->record('billing')?->all());
        self::assertSame(['first_name' => 'Bob', 'last_name' => 'Smith'], $bob->record('shipping')?->all(), 'no address: just the name');
        self::assertSame('ONLINE_STORE', $ada->nullableString('creation_source'));
    }

    public function testOrders(): void
    {
        [$shipped, $unpaid] = $this->mapAll('v1', Kind::Order, new OrderMapper());
        $products = $this->mapAll('v1', Kind::Product, new ItemMapper(false), 3);

        self::assertSame('#ORDER_1', $shipped->string('name'));
        self::assertSame('CAD', $shipped->string('currency'));
        self::assertSame('ada@example.com', $shipped->nullableString('email'));
        self::assertSame('gid://square_online/Customer/CUST_ADA', $shipped->nullableString('customer_gid'));
        self::assertSame('completed', $shipped->string('status'));
        self::assertFalse($shipped->bool('prices_include_tax'));
        self::assertSame('T5J 1A1', $shipped->record('shipping')?->nullableString('postcode'));
        [$mugLine, $apronLine] = $shipped->records('line_items');
        self::assertSame('64', $mugLine->string('subtotal'), '2 × 32');
        self::assertSame('64', $mugLine->string('total'));
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'amount' => '3.2']], $mugLine->raw('taxes'));
        self::assertSame('gid://square_online/Item/ITEM_MUG', $mugLine->nullableString('product_gid'));
        self::assertSame($products[0]->records('variants')[0]->string('gid'), $mugLine->nullableString('variant_gid'), 'a line points at the variant the item mapped');
        self::assertSame($products[1]->records('variants')[1]->string('gid'), $apronLine->nullableString('variant_gid'));
        self::assertSame('48', $apronLine->string('subtotal'), 'before the 10% discount');
        self::assertSame('43.2', $apronLine->string('total'));
        self::assertSame(['Variation' => 'Charcoal'], $apronLine->stringMap('attributes'));
        self::assertSame([['title' => 'Shipping', 'code' => null, 'source' => 'square', 'total' => '10', 'taxes' => [['title' => 'GST', 'rate' => '0.05', 'amount' => '0.5']]]], $shipped->raw('shipping_lines'));
        self::assertSame('10', $shipped->string('shipping_total'));
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'order_amount' => null]], $shipped->raw('tax_lines'));
        self::assertSame('5.86', $shipped->string('tax_total'));
        self::assertSame('4.8', $shipped->string('discount_total'));
        self::assertSame('123.06', $shipped->string('total'));
        self::assertSame([], $shipped->raw('fees'));
        self::assertSame('2026-09-03T12:01:00Z', $shipped->nullableString('processed_at'));
        self::assertSame('2026-09-04T09:00:00Z', $shipped->nullableString('closed_at'));
        self::assertSame('Leave at the side door', $shipped->nullableString('customer_note'));
        self::assertSame('Square (CARD)', $shipped->nullableString('payment_method_title'));
        self::assertSame('PAY_1', $shipped->nullableString('transaction_id'));
        self::assertSame([[
            'gid' => 'gid://square_online/Fulfillment/FUL_1-COMPLETED',
            'created_at' => '2026-09-04T09:00:00Z',
            'author' => null,
            'message' => 'Square shipment completed: Canada Post CP123456789CA',
        ]], $shipped->raw('notes'));
        self::assertSame([['CP123456789CA', 'Canada Post']], array_map(static fn(Values $parcel): array => [$parcel->string('number'), $parcel->nullableString('carrier')], $shipped->records('tracking')), 'what the customer follows the parcel with');
        self::assertSame('Fall sale', $shipped->records('discounts')[0]->nullableString('name'), 'discounts are mirrored as meta');

        self::assertSame('pending', $unpaid->string('status'), 'open and unpaid');
        self::assertNull($unpaid->nullableString('processed_at'));
        self::assertSame([], $unpaid->raw('shipping_lines'), 'a pickup has no shipping');
        self::assertSame('Pay at pickup', $unpaid->nullableString('customer_note'));
        self::assertSame('Square pickup proposed', $unpaid->records('notes')[0]->string('message'));
    }

    public function testRefundsAndNewOrders(): void
    {
        [$refunded, , $new] = $this->mapAll('v2', Kind::Order, new OrderMapper());

        self::assertSame('completed', $refunded->string('status'), 'partially refunded');
        $refund = $refunded->records('refunds')[0];
        self::assertSame('gid://square_online/Refund/REF_1', $refund->string('gid'));
        self::assertSame('10', $refund->string('amount'));
        self::assertSame('Chipped handle', $refund->nullableString('note'));
        self::assertSame('2026-09-06T15:00:00Z', $refund->nullableString('created_at'));
        self::assertSame('processing', $new->string('status'), 'open and paid');
        self::assertSame('gid://square_online/Customer/CUST_GRACE', $new->nullableString('customer_gid'));
        self::assertSame('57.75', $new->string('total'));
    }

    public function testOrderStatusRules(): void
    {
        self::assertSame('pending', OrderMapper::status('OPEN', false, false));
        self::assertSame('processing', OrderMapper::status('OPEN', true, false));
        self::assertSame('completed', OrderMapper::status('COMPLETED', true, false));
        self::assertSame('refunded', OrderMapper::status('COMPLETED', true, true));
        self::assertSame('cancelled', OrderMapper::status('CANCELED', false, true));
        self::assertSame('pending', OrderMapper::status('SOMETHING_NEW', true, false));
    }

    public function testReturnsAreRefundsOnTheSaleTheyReturnFrom(): void
    {
        self::assertSame(
            ['gid://square_online/Return/ORDER_4', 'gid://square_online/Return/ORDER_5', 'gid://square_online/Return/ORDER_7'],
            array_map(static fn(Node $node): string => $node->id(), $this->nodes('v2', Kind::Return)),
            'return orders, exchanges and no-receipt returns are returns; sales are not',
        );
        [$return, $exchange, $noReceipt] = $this->mapAll('v2', Kind::Return, new ReturnMapper());
        self::assertSame([], $noReceipt->strings('order_gids'));
        self::assertSame('37', $noReceipt->record('no_receipt')?->string('total'), 'the no-receipt return in the fixture');

        self::assertSame(['gid://square_online/Order/ORDER_1'], $return->strings('order_gids'));
        [$refund] = $return->records('refunds');
        self::assertSame('gid://square_online/Refund/ORDER_4:RET_4', $refund->string('gid'));
        self::assertSame('gid://square_online/Order/ORDER_1', $refund->string('order_gid'));
        self::assertSame('33.6', $refund->string('amount'));
        self::assertSame('Wrong colour', $refund->nullableString('note'));
        self::assertSame(['gid://square_online/Refund/REF_4'], $refund->strings('refund_gids'), 'the money Square refunded, so it is never counted twice');
        [$line] = $refund->records('lines');
        self::assertSame('gid://square_online/OrderLineItem/ORDER_1-LINE_1', $line->nullableString('line_item_gid'), "the sale's own line");
        self::assertSame([1, '32', '1.6'], [$line->int('quantity'), $line->string('subtotal'), $line->string('tax')]);
        self::assertSame([['title' => 'GST', 'amount' => '1.6']], $line->raw('taxes'));

        $credit = $exchange->records('refunds')[0];
        self::assertSame('45.36', $credit->string('amount'), 'the returned apron, after its discount, with its tax');
        self::assertSame('43.2', $credit->records('lines')[0]->string('subtotal'));
    }

    public function testAnExchangeSellsItsNewItemsWithTheReturnCreditAsMeta(): void
    {
        $orders = $this->mapAll('v2', Kind::Order, new OrderMapper());
        self::assertSame(['#ORDER_1', '#ORDER_2', '#ORDER_3', '#ORDER_5', '#ORDER_6'], array_map(static fn(Values $order): string => $order->string('name'), $orders), 'the return-only order is not a sale');
        $exchange = $orders[3];

        self::assertSame('33.6', $exchange->string('total'));
        self::assertSame('45.36', $exchange->nullableString('exchange_credit'));
        self::assertCount(1, $exchange->records('line_items'));
        self::assertNull($orders[0]->nullableString('exchange_credit'));
    }

    public function testAnOrderNamesTheWooCommerceOrderItMayBeACopyOf(): void
    {
        $echo = $this->mapAll('v2', Kind::Order, new OrderMapper())[4];

        self::assertSame(
            array_map(static fn(string $key): array => ['key' => $key, 'value' => 'ORDER_6'], OrderMapper::WOOCOMMERCE_SQUARE_ORDER_META),
            $echo->raw('original_meta'),
        );
        self::assertContains('_wc_square_credit_card_square_order_id', OrderMapper::WOOCOMMERCE_SQUARE_ORDER_META);
    }

    public function testAFailedReturnReturnsNothing(): void
    {
        $return = $this->nodes('v2', Kind::Return)[0];
        $raw = $return->raw();
        $failed = Values::of((new ReturnMapper())->map(new Node([...$raw, 'refunds' => [['id' => 'REF_X', 'status' => 'REJECTED']]], $return->id())));
        self::assertSame([], $failed->records('refunds'));
        self::assertSame(['gid://square_online/Order/ORDER_1'], $failed->strings('order_gids'), 'still pointing at its sale, so earlier refunds are removed');
        self::assertNull($failed->record('no_receipt'));
    }

    public function testANoReceiptReturnIsAReturnWithNoOriginalOrder(): void
    {
        $return = $this->nodes('v2', Kind::Return)[0];
        $noReceipt = [
            'uid' => 'RET_X',
            'return_line_items' => [
                ['uid' => 'RL_1', 'name' => 'Mug', 'quantity' => '2', 'catalog_object_id' => 'VAR_MUG', 'total_money' => ['amount' => 3600, 'currency' => 'CAD']],
                ['uid' => 'RL_2', 'quantity' => '1', 'total_money' => ['amount' => 500, 'currency' => 'CAD']],
            ],
            'return_amounts' => ['total_money' => ['amount' => 4100, 'currency' => 'CAD']],
        ];
        $mapped = Values::of((new ReturnMapper())->map(new Node([...$return->raw(), 'customer_id' => 'CUST_9', 'returns' => [$noReceipt]], $return->id())));

        self::assertSame([], $mapped->strings('order_gids'), 'it returns from no sale');
        self::assertSame([], $mapped->records('refunds'), 'a WooCommerce refund needs a sale');
        $record = $mapped->record('no_receipt');
        self::assertNotNull($record);
        self::assertSame(['41', 'CAD', 'completed', 'refund'], [$record->string('total'), $record->nullableString('currency'), $record->string('status'), $record->string('resolution')]);
        self::assertSame('gid://square_online/Customer/CUST_9', $record->nullableString('customer_gid'));
        [$mug, $custom] = $record->records('items');
        self::assertSame(['gid://square_online/ItemVariation/VAR_MUG', 'Mug', 2, '36'], [$mug->nullableString('variant_gid'), $mug->string('name'), $mug->int('quantity'), $mug->string('amount')]);
        self::assertSame([null, '', 1, '5'], [$custom->nullableString('variant_gid'), $custom->string('name'), $custom->int('quantity'), $custom->string('amount')], 'a custom amount has no product and no name');

        $failed = Values::of((new ReturnMapper())->map(new Node([...$return->raw(), 'returns' => [$noReceipt], 'refunds' => [['id' => 'REF_X', 'status' => 'REJECTED']]], $return->id())));
        self::assertSame('cancelled', $failed->record('no_receipt')?->string('status'), 'every refund failed: nothing came back');
    }

    public function testMixedInclusiveAndAdditiveTaxesAreUnsupported(): void
    {
        $order = $this->nodes('v1', Kind::Order)[0];
        $taxes = $order->raw()['taxes'] ?? [];
        $inclusive = ['uid' => 'TAX_VAT', 'name' => 'VAT', 'type' => 'INCLUSIVE', 'percentage' => '20'];

        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage('mixes inclusive and additive taxes');
        (new OrderMapper())->map(new Node([...$order->raw(), 'taxes' => [...(is_array($taxes) ? $taxes : []), $inclusive]]));
    }

    public function testMoneyIsExactInEveryCurrencysMinorUnit(): void
    {
        self::assertSame('0.05', Fields::money(new Node(['price' => ['amount' => 5, 'currency' => 'CAD']]), 'price'));
        self::assertSame('500', Fields::money(new Node(['price' => ['amount' => 500, 'currency' => 'JPY']]), 'price'), 'zero-decimal currency');
        self::assertSame('1.25', Fields::money(new Node(['price' => ['amount' => 1250, 'currency' => 'KWD']]), 'price'), 'three-decimal currency');
        self::assertNull(Fields::money(new Node(['price' => ['currency' => 'CAD']]), 'price'));
        $this->expectException(Unsupported::class);
        Fields::money(new Node(['price' => ['amount' => 100, 'currency' => 'BTC']]), 'price');
    }

    public function testFractionalQuantitiesAreUnsupported(): void
    {
        self::assertSame(3, Fields::wholeQuantity('3.000', 'stock'));
        $this->expectException(Unsupported::class);
        Fields::wholeQuantity('2.5', 'stock');
    }

    public function testAPricingRuleIsADiscountRule(): void
    {
        [$rule] = $this->nodes('v1', Kind::Discount);
        $mapped = Values::of((new DiscountMapper())->map($rule) ?? self::fail('mapped'));

        self::assertSame('gid://square_online/PricingRule/RULE_TWO_OFF', $rule->id());
        self::assertSame([], $mapped->strings('codes'), 'Square discounts have no code');
        // Edmonton's offset comes from the zone database (Alberta's rules may change), so the test asks it too.
        $utc = static fn(string $local): string => (new DateTimeImmutable($local, new DateTimeZone('America/Edmonton')))
            ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        self::assertSame([DiscountRuleContract::rule(
            'Mugs and aprons, 10% off two',
            DiscountRuleContract::PRODUCT,
            DiscountRuleContract::PERCENT,
            10.0,
            startsAt: $utc('2026-09-01 00:00:00'),
            endsAt: $utc('2027-01-01 00:00:00'),
            variantGids: [Fields::variationId('VAR_APRON_NAT')],
            collectionGids: [Fields::id('Category', 'CAT_MUGS')],
            minQuantity: 2,
            cap: 5.0,
            minOrder: 30.0,
        )], array_map(static fn(Values $r): array => $r->all(), $mapped->records('rules')), 'the dates are Edmonton days; the end is the end of its day');
    }

    public function testPricingRulesDiscountRulesCannotExpress(): void
    {
        [$rule] = $this->nodes('v1', Kind::Discount);
        $raw = $rule->raw();
        $data = $raw['pricing_rule_data'];
        self::assertIsArray($data);
        $discount = $raw['discount_object'];
        self::assertIsArray($discount);
        $cases = [
            'in another way than buy X get Y' => ['pricing_rule_data' => [...$data, 'exclude_products_id' => 'SET_X']],
            'has deprecated' => ['pricing_rule_data' => [...$data, 'apply_products_id' => 'SET_Y']],
            'all of some items' => ['match_set' => ['product_set_data' => ['product_ids_any' => ['CAT_MUGS'], 'quantity_max' => 3]]],
            'only a fixed percentage' => ['discount_object' => [...$discount, 'discount_data' => ['name' => '$5 off', 'discount_type' => 'FIXED_AMOUNT', 'amount_money' => ['amount' => 500, 'currency' => 'CAD']]]],
        ];
        foreach ($cases as $why => $change) {
            try {
                (new DiscountMapper())->map(new Node([...$raw, ...$change], $rule->id()));
                self::fail($why);
            } catch (Unsupported $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        self::assertNull((new DiscountMapper())->map(new Node([...$raw, 'is_deleted' => true], $rule->id())), 'a deleted rule');
    }

    public function testBuyXGetYForACustomerGroup(): void
    {
        $rule = $this->nodes('v2', Kind::Discount)[1];
        $mapped = Values::of((new DiscountMapper())->map($rule) ?? self::fail('mapped'));

        self::assertSame([DiscountRuleContract::rule(
            'Trade: two aprons, a mug at half price',
            DiscountRuleContract::BUY_X_GET_Y,
            DiscountRuleContract::PERCENT,
            50.0,
            productGids: [Fields::id('Item', 'ITEM_APRON')],
            segments: ['gid://square_online/CustomerGroup/GRP_TRADE'],
            buy: 2,
            get: 1,
            getCollectionGids: [Fields::id('Category', 'CAT_MUGS')],
        )], array_map(static fn(Values $r): array => $r->all(), $mapped->records('rules')));

        [$bob] = array_values(array_filter($this->nodes('v2', Kind::Customer), static fn(Node $customer): bool => $customer->id() === 'gid://square_online/Customer/CUST_BOB'));
        self::assertSame(['gid://square_online/CustomerGroup/GRP_TRADE'], Values::of((new CustomerMapper())->map($bob))->strings('discount_segments'), 'which its members have');
    }

    public function testTimePeriodsAreTimesOfTheWeek(): void
    {
        $happy = $this->nodes('v2', Kind::Discount)[2];
        $mapped = Values::of((new DiscountMapper())->map($happy) ?? self::fail('mapped'));
        $rule = $mapped->records('rules')[0];

        self::assertSame([['day' => 4, 'start' => 1020, 'minutes' => 120], ['day' => 5, 'start' => 1020, 'minutes' => 120]], $rule->raw('times'), 'Thursday and Friday, 17:00 to 19:00');
        self::assertSame((new DateTimeImmutable('2026-10-01', new DateTimeZone('America/Edmonton')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'), $rule->string('starts_at'), 'not before they first repeat');

        $this->expectException(SourceError::class);
        (new DiscountMapper())->map(new Node([...$happy->raw(), 'time_periods' => []], $happy->id()));
    }

    public function testHowTimePeriodsRepeat(): void
    {
        $times = static fn(string $rest): array => array_map(static fn(array $time): string => implode(' ', $time), TimePeriod::read('Rule', "BEGIN:VEVENT\r\nDTSTART:20261003T220000\r\n{$rest}\r\nEND:VEVENT")->times);

        self::assertSame(['6 1320 240'], $times("DURATION:PT4H\r\nRRULE:FREQ=WEEKLY"), "the start's own day, a Saturday");
        self::assertSame(['1 1320 120', '3 1320 120'], $times("DURATION:P2H\r\nRRULE:FREQ=WEEKLY;BYDAY=MO,WE;INTERVAL=1;WKST=SU"), "as Square's example writes a duration");
        self::assertCount(7, $times("DURATION:PT1H30M\r\nRRULE:FREQ=DAILY"));
        self::assertSame(['6 1320 1440', '7 1320 1440', '1 1320 60'], $times("DURATION:P2DT59M59S\r\nRRULE:FREQ=WEEKLY;BYDAY=SA"), 'longer than a day');

        $refused = [];
        $cases = [
            'once' => 'DURATION:PT1H', 'monthly' => "DURATION:PT1H\nRRULE:FREQ=MONTHLY", 'every other week' => "DURATION:PT1H\nRRULE:FREQ=WEEKLY;INTERVAL=2",
            'until a day' => "DURATION:PT1H\nRRULE:FREQ=WEEKLY;UNTIL=20270101T000000", 'longer than a week' => "DURATION:P8D\nRRULE:FREQ=WEEKLY", 'no time at all' => "DURATION:PT0H\nRRULE:FREQ=WEEKLY",
        ];
        foreach ($cases as $case => $rest) {
            try {
                $times($rest);
            } catch (Unsupported) {
                $refused[] = $case;
            }
        }
        self::assertSame(array_keys($cases), $refused);
        foreach (["DURATION:PT1H\nRRULE:FREQ=WEEKLY;BYDAY=XX", "DURATION:soon\nRRULE:FREQ=WEEKLY"] as $rest) {
            try {
                $times($rest);
                self::fail($rest);
            } catch (SourceError) {
                self::addToAssertionCount(1);
            }
        }
        $this->expectException(SourceError::class);
        TimePeriod::read('Rule', 'DTSTART:tomorrow');
    }

    public function testBuyXGetYThatSquareDoesNotExplain(): void
    {
        $rule = $this->nodes('v2', Kind::Discount)[1];
        $raw = $rule->raw();
        $sets = $raw['inner_sets'];
        self::assertIsArray($sets);
        $mug = static fn(array $set): array => ['inner_sets' => [...$sets, 'SET_ONE_MUG' => ['product_set_data' => $set]]];
        $cases = [
            'a minimum or maximum quantity' => $mug(['product_ids_any' => ['CAT_MUGS'], 'quantity_min' => 1]),
            'on the same items it needs' => $mug(['product_ids_any' => ['CAT_MUGS', 'ITEM_APRON']]),
            'the same items' => $mug(['all_products' => true]),
            'in another way than buy X get Y' => ['match_set' => ['product_set_data' => ['product_ids_all' => ['SET_TWO_APRONS', 'SET_ONE_MUG'], 'quantity_exact' => 2]]],
        ];
        foreach ($cases as $why => $change) {
            try {
                (new DiscountMapper())->map(new Node([...$raw, ...$change], $rule->id()));
                self::fail($why);
            } catch (Unsupported $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        $one = Values::of((new DiscountMapper())->map(new Node([...$raw, ...$mug(['product_ids_any' => ['CAT_MUGS']])], $rule->id())) ?? self::fail('mapped'));
        self::assertSame(1, $one->records('rules')[0]->int('get'), 'no quantity is one');
    }

    public function testSubscriptionPlans(): void
    {
        $plans = $this->nodes('v1', Kind::SellingPlan);
        $mapped = array_map(static fn(Node $plan): Desired => (new PlanMapper())->map($plan), $plans);
        $items = [Fields::itemId('ITEM_APRON'), Fields::itemId('ITEM_MUG')];

        self::assertSame(['gid://square_online/SubscriptionPlanVariation/PLANVAR_MONTH', 'gid://square_online/SubscriptionPlanVariation/PLANVAR_QUARTER'], array_column($mapped, 'gid'));
        self::assertSame(SellingPlanContract::plan('Pottery club: Monthly', 'month', 1, $items, [], discount: 15.0), $mapped[0]->fields, "the plan's items and its categories', without the gift card");
        self::assertSame(SellingPlanContract::plan('Pottery club: Quarterly', 'month', 3, $items, [], 14, 0.0, '25', 4, false), $mapped[1]->fields, 'a free first phase is a trial; not sold at the main location');
        self::assertSame([], [...$mapped[0]->warnings, ...$mapped[1]->warnings]);
    }

    public function testSubscriptionPlansASellingPlanCannotExpress(): void
    {
        [$month, $quarter] = $this->nodes('v1', Kind::SellingPlan);
        $phase = static fn(string $cadence, int $ordinal, int $cents, ?int $periods): array => ['cadence' => $cadence, 'ordinal' => $ordinal, 'recurring_price_money' => ['amount' => $cents, 'currency' => 'CAD'], ...($periods === null ? [] : ['periods' => $periods])];
        $phases = static fn(array ...$phases): array => ['subscription_plan_variation_data' => ['name' => 'Club', 'phases' => $phases]];

        $trial = (new PlanMapper())->map(new Node([...$quarter->raw(), ...$phases($phase('ANNUAL', 1, 9900, null), $phase('MONTHLY', 0, 0, 2))], $quarter->id()));
        self::assertSame([60, 'year', '99'], [$trial->fields['trial_days'], $trial->fields['interval'], $trial->fields['fixed_price']], 'phases in their order, whatever the list says');
        self::assertCount(1, $trial->warnings, 'two free months are taken as 60 days');

        $cases = [
            'changes its price' => $phases($phase('MONTHLY', 0, 500, 3), $phase('MONTHLY', 1, 900, null)),
            'not offered on any item' => ['eligible_items' => []],
            'one uncapped percentage' => ['discount_objects' => []],
            'no phases' => $phases(),
        ];
        foreach ($cases as $why => $change) {
            try {
                (new PlanMapper())->map(new Node([...$month->raw(), ...$change], $month->id()));
                self::fail($why);
            } catch (Unsupported $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function testSubscriptions(): void
    {
        [$ada, $old] = array_map(static fn(Node $node): Desired => (new SubscriptionMapper())->map($node), $this->nodes('v1', Kind::Subscription));
        // Edmonton's offset comes from the zone database (Alberta's rules may change), so the test asks it too.
        $utc = static fn(string $day): string => (new DateTimeImmutable($day, new DateTimeZone('America/Edmonton')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        self::assertSame('gid://square_online/Subscription/SUB_ADA', $ada->gid);
        self::assertSame(SubscriptionContract::contract(
            SubscriptionContract::OPEN,
            Fields::id('Customer', 'CUST_ADA'),
            Fields::id('SubscriptionPlanVariation', 'PLANVAR_MONTH'),
            'month',
            1,
            null,
            1,
            $utc('2026-10-01'),
            31,
            $utc('2026-08-31'),
            null,
            'CAD',
            [SubscriptionContract::line(Fields::variationId('VAR_MUG'), 2, '27.2')],
        ), $ada->fields, "the items' price less the plan's 15%, billed next the day after it is charged through");
        self::assertSame(SubscriptionContract::CANCELLED, $old->fields['state']);
        self::assertSame($utc('2025-12-14'), $old->fields['ended_at']);
        self::assertSame([SubscriptionContract::line(Fields::variationId('VAR_APRON_NAT'), 1, '20')], $old->fields['lines'], "the subscription's own price, not the plan's");
        self::assertSame([3, 4, 2], [$old->fields['count'], $old->fields['max_cycles'], $old->fields['cycles']]);
    }

    public function testSubscriptionsWithoutAProductAreUnsupported(): void
    {
        [$ada, $old] = $this->nodes('v1', Kind::Subscription);
        $template = $old->raw()['template'];
        self::assertIsArray($template);
        self::assertIsArray($template['line_items']);
        $cases = [
            'names no item' => ['template' => null],
            'no longer has the plan' => ['plan' => null],
            'one price for several items' => ['template' => [...$template, 'line_items' => [...$template['line_items'], ...$template['line_items']]]],
            'custom amount' => ['template' => [...$template, 'line_items' => [['quantity' => '1', 'base_price_money' => ['amount' => 100, 'currency' => 'CAD']]]]],
        ];
        foreach ($cases as $why => $change) {
            try {
                (new SubscriptionMapper())->map(new Node([...$old->raw(), ...$change], $old->id()));
                self::fail($why);
            } catch (Unsupported $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }

        $unbilled = $ada->raw();
        unset($unbilled['charged_through_date']);
        $pending = (new SubscriptionMapper())->map(new Node([...$unbilled, 'status' => 'PENDING'], $ada->id()));
        self::assertSame($pending->fields['started_at'], $pending->fields['next_billing_at'], 'one not billed yet starts on its start date');
    }

    /** @return list<Values> */
    private function mapAll(string $state, Kind $kind, Mapper $mapper, ?int $limit = null): array
    {
        return array_map(
            static fn(Node $node): Values => Values::of($mapper->map($node) ?? self::fail('mapped to nothing')),
            array_slice($this->nodes($state, $kind), 0, $limit),
        );
    }

    /** @return list<Node> */
    private function nodes(string $state, Kind $kind): array
    {
        $reader = $this->reader($state);
        $nodes = [];
        $cursor = null;
        do {
            $page = $reader->page($kind, $cursor, null, '');
            $nodes = [...$nodes, ...$page->nodes];
            $cursor = $page->endCursor;
        } while ($page->hasNextPage);

        return $nodes;
    }

    private function reader(string $state): SquareOnlineReader
    {
        return SquareOnlineReader::connect('https://connect.squareup.test', 'fixture-access-token', new ScriptedTransport(new FixtureResponder('square_online', $state)), new RecordingSleeper());
    }
}
