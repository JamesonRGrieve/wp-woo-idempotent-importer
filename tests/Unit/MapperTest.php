<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\Shopify\Connection;
use IdempotentImporter\Source\Shopify\GraphQlClient;
use IdempotentImporter\Source\Shopify\Mapping\ArticleMapper;
use IdempotentImporter\Source\Shopify\Mapping\BlogMapper;
use IdempotentImporter\Source\Shopify\Mapping\CollectionMapper;
use IdempotentImporter\Source\Shopify\Mapping\CommentMapper;
use IdempotentImporter\Source\Shopify\Mapping\CustomerMapper;
use IdempotentImporter\Source\Shopify\Mapping\DeliveryProfileMapper;
use IdempotentImporter\Source\Shopify\Mapping\DiscountMapper;
use IdempotentImporter\Source\Shopify\Mapping\DraftOrderMapper;
use IdempotentImporter\Source\Shopify\Mapping\FileMapper;
use IdempotentImporter\Source\Shopify\Mapping\MenuMapper;
use IdempotentImporter\Source\Shopify\Mapping\OrderMapper;
use IdempotentImporter\Source\Shopify\Mapping\PageMapper;
use IdempotentImporter\Source\Shopify\Mapping\ProductMapper;
use IdempotentImporter\Source\Shopify\Mapping\ShopMapper;
use IdempotentImporter\Source\Shopify\Mapping\UrlRedirectMapper;
use IdempotentImporter\Source\Shopify\QueryLibrary;
use IdempotentImporter\Source\Shopify\Reader;
use IdempotentImporter\Source\Shopify\ShopifyTokenAuthorizer;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use IdempotentImporter\Tests\Support\ShopifyResponder;
use PHPUnit\Framework\TestCase;

/** Every mapper, run over the v1 store exactly as the importer reads it. */
final class MapperTest extends TestCase
{
    public function testShop(): void
    {
        $shop = $this->values(new ShopMapper(), $this->reader()->shop());

        self::assertSame('CAD', $shop->string('currency'));
        self::assertSame('g', $shop->string('weight_unit'));
        self::assertSame('AB', $shop->record('address')?->string('state'));
        $refund = $shop->records('policies')[0];
        self::assertSame('REFUND_POLICY', $refund->string('type'));
        self::assertNull($refund->nullableString('role'), 'a refund policy has no WordPress page setting');
        self::assertSame(['/policies/refund-policy'], $refund->strings('legacy_paths'));
    }

    public function testShopWithoutThePoliciesScopeMirrorsItsSettingsAndNamesTheGap(): void
    {
        $shop = $this->reader()->shop()->raw();
        unset($shop['shopPolicies']);
        $shop[Reader::POLICIES_DENIED] = 'ShopPolicies: Access denied for shopPolicies field.';
        $mapper = new ShopMapper();

        $desired = $mapper->map(new Node($shop, 'shop'));
        $complete = $mapper->map($this->reader()->shop());

        self::assertNull($desired->fields['policies'], 'unknown, so the policy pages are left as they are');
        self::assertSame('CAD', Values::of($desired)->string('currency'));
        self::assertSame(['Shop policies not mirrored: the app lacks the read_legal_policies access scope (Shopify: ShopPolicies: Access denied for shopPolicies field.)'], $desired->warnings);
        self::assertSame([], $complete->warnings);
        self::assertSame(array_diff_key($complete->fields, ['policies' => true]), array_diff_key($desired->fields, ['policies' => true]));
    }

    public function testFiles(): void
    {
        [$image, $pdf] = $this->mapAll(Kind::File, new FileMapper());

        self::assertSame('http://shopify-fake:8080/cdn/shop/files/storefront.png', Values::of($image)->string('url'));
        self::assertSame('GenericFile', Values::of($pdf)->string('type'));
    }

    public function testCollections(): void
    {
        [$bras, $sale] = $this->mapAll(Kind::Collection, new CollectionMapper());

        self::assertSame(['/collections/bras'], $bras->legacyPaths);
        self::assertSame('Bras | Fixture Boutique', Values::of($bras)->seo()['title']);
        $rules = Values::of($sale)->record('smart_rules') ?? self::fail('the sale collection has rules');
        self::assertSame(['column' => 'IS_PRICE_REDUCED', 'relation' => 'IS_SET', 'condition' => ''], $rules->records('rules')[0]->all());
        self::assertSame('custom.care', $rules->records('rules')[1]->string('metafield'));
        self::assertFalse($rules->bool('disjunctive'));
        self::assertNull(Values::of($bras)->record('smart_rules'));
        self::assertSame(['custom.banner' => ['type' => 'single_line_text_field', 'value' => 'Up to 50% off']], Values::of($sale)->metafields());
    }

    public function testProducts(): void
    {
        $nodes = $this->nodes(Kind::Product);
        $mapper = new ProductMapper(false);
        $scarf = Values::of($mapper->map($nodes[0]));
        $variant = $scarf->records('variants')[0];

        self::assertTrue($scarf->bool('simple'));
        self::assertSame('Atelier North', $scarf->nullableString('brand'));
        self::assertSame('gid://shopify/TaxonomyCategory/aa-2-26', $scarf->nullableString('category_id'));
        self::assertSame(['gid://shopify/Collection/202'], $scarf->strings('collections'));
        self::assertSame('80', $variant->string('regular_price'));
        self::assertSame('60', $variant->string('sale_price'));
        self::assertSame('22.5', $variant->string('cost'));
        self::assertSame(['value' => '120', 'unit' => 'g'], $variant->record('weight')?->all());
        self::assertSame([], $scarf->records('attributes'));

        $braDesired = $mapper->map($nodes[1]);
        $bra = Values::of($braDesired);
        self::assertFalse($bra->bool('simple'));
        self::assertSame(['34B', '36C'], $bra->records('attributes')[0]->strings('values'));
        self::assertSame(['Size' => '36C', 'Color' => 'Beige'], $bra->records('variants')[1]->stringMap('options'));
        self::assertTrue($bra->records('variants')[0]->bool('backorders'));
        self::assertSame('Video', $bra->records('other_media')[0]->string('type'));
        self::assertCount(2, $bra->records('images'));
        self::assertSame(['"Everyday Bra" has 1 variant(s) without a SKU; WooCommerce Square needs one on each.'], $braDesired->warnings);

        $generated = Values::of((new ProductMapper(true))->map($nodes[1]))->records('variants')[1];
        self::assertSame('shopify-3022', $generated->string('sku'));

        $this->expectException(Unsupported::class);
        $mapper->map($nodes[2]);
    }

    public function testCustomers(): void
    {
        [$avery, $sam] = $this->mapAll(Kind::Customer, new CustomerMapper());
        $a = Values::of($avery);

        self::assertSame('avery.lin@example.com', $a->string('email'));
        self::assertSame('shopify-401', $a->string('username'));
        self::assertSame('T5J 1A1', $a->record('billing')?->string('postcode'));
        self::assertSame('Lin Design', $a->records('extra_addresses')[0]->string('company'));
        self::assertSame('SUBSCRIBED', $a->record('email_marketing')?->string('state'));
        self::assertSame([], Values::of($sam)->record('billing')?->all());
    }

    public function testDiscounts(): void
    {
        $nodes = $this->nodes(Kind::Discount);
        $mapper = new DiscountMapper();
        $fall = Values::of($mapper->map($nodes[0]));

        self::assertSame(['FALL15', 'AUTUMN15'], $fall->strings('codes'));
        self::assertSame('percent', $fall->string('discount_type'));
        self::assertSame('15', $fall->string('amount'));
        self::assertSame('50', $fall->string('minimum_subtotal'));
        self::assertSame(['gid://shopify/Collection/201'], $fall->strings('collection_gids'));
        self::assertTrue(Values::of($mapper->map($nodes[1]))->bool('free_shipping'));

        $this->expectException(Unsupported::class);
        $mapper->map($nodes[2]);
    }

    public function testAutomaticDiscountsAreDiscountRules(): void
    {
        $nodes = $this->nodes(Kind::Discount);
        $mapper = new DiscountMapper();

        $mugs = Values::of($mapper->map($nodes[3]));
        self::assertSame([], $mugs->strings('codes'), 'no coupon');
        self::assertSame([DiscountRuleContract::rule(
            'Two mugs, 10% off',
            DiscountRuleContract::PRODUCT,
            DiscountRuleContract::PERCENT,
            10.0,
            startsAt: '2026-09-01T00:00:00Z',
            productGids: ['gid://shopify/Product/301'],
            minQuantity: 2,
            exclusive: true,
        )], array_map(static fn(Values $rule): array => $rule->all(), $mugs->records('rules')));

        $shipping = Values::of($mapper->map($nodes[4]));
        self::assertSame([DiscountRuleContract::rule(
            'Free shipping over $75',
            DiscountRuleContract::SHIPPING,
            DiscountRuleContract::PERCENT,
            100.0,
            startsAt: '2026-09-01T00:00:00Z',
            endsAt: '2026-12-31T23:59:59Z',
            minSubtotal: 75.0,
        )], array_map(static fn(Values $rule): array => $rule->all(), $shipping->records('rules')), 'combines with product discounts: not exclusive');
    }

    public function testACodeDiscountNeedingAMinimumQuantityIsARuleRedeemedByItsCode(): void
    {
        $fall = $this->nodes(Kind::Discount)[0];
        $raw = $fall->raw();
        $discount = $raw['discount'];
        self::assertIsArray($discount);
        $quantity = ['__typename' => 'DiscountMinimumQuantity', 'greaterThanOrEqualToQuantity' => '3'];
        $codes = ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => [['code' => 'FALL15']]];
        $mapped = Values::of((new DiscountMapper())->map(new Node([...$raw, 'discount' => [...$discount, 'minimumRequirement' => $quantity, 'codes' => $codes]], $fall->id())));

        self::assertSame([], $mapped->strings('codes'));
        $rule = $mapped->records('rules')[0];
        self::assertSame('FALL15', $rule->nullableString('code'));
        self::assertSame(3, $rule->int('min_quantity'));
        self::assertSame(100, $rule->int('usage_limit'));
        self::assertSame(1, $rule->int('customer_limit'), 'once per customer');
        self::assertSame(['gid://shopify/Collection/201'], $rule->strings('collection_gids'));

        $this->expectException(Unsupported::class);
        (new DiscountMapper())->map(new Node([...$raw, 'discount' => [...$discount, 'minimumRequirement' => $quantity]], $fall->id()));
    }

    public function testOrders(): void
    {
        [$paid, $cancelled, $fullyRefunded] = $this->mapAll(Kind::Order, new OrderMapper());
        $refunded = Values::of($fullyRefunded);
        self::assertSame('refunded', $refunded->string('status'));
        self::assertSame('118.59', $refunded->string('total'));
        self::assertSame(['118.59'], array_map(static fn(Values $refund): string => $refund->string('amount'), $refunded->records('refunds')));
        $order = Values::of($paid);

        self::assertSame('completed', $order->string('status'));
        self::assertSame('#1001', $order->string('name'));
        self::assertSame('137.76', $order->string('total'));
        self::assertSame('61.2', $order->records('line_items')[1]->string('total'));
        self::assertSame('0.5', $order->records('shipping_lines')[0]->records('taxes')[0]->string('amount'));
        self::assertSame('gid://shopify/LineItem/8101', $order->records('refunds')[0]->records('lines')[0]->string('line_item_gid'));
        self::assertSame('Called customer about size.', $order->records('notes')[0]->string('message'));
        self::assertSame(
            'Shopify fulfillment #1001-F1 (SUCCESS): Canada Post 1234567890 https://www.canadapost-postescanada.ca/track/1234567890',
            $order->records('notes')[1]->string('message'),
        );
        self::assertSame('gid://shopify/Fulfillment/8301', $order->records('notes')[1]->string('gid'));
        self::assertCount(2, $order->records('notes'));
        self::assertSame('ch_123', $order->string('transaction_id'));
        self::assertSame(['Gift message' => 'Happy birthday'], $order->stringMap('custom_attributes'));

        $void = Values::of($cancelled);
        self::assertSame('cancelled', $void->string('status'));
        self::assertNull($void->records('line_items')[0]->nullableString('product_gid'));
    }

    public function testOrderStatusRules(): void
    {
        self::assertSame('processing', OrderMapper::status(null, 'PAID', 'UNFULFILLED'));
        self::assertSame('completed', OrderMapper::status(null, 'PAID', 'FULFILLMENT_NOT_REQUIRED'));
        self::assertSame('on-hold', OrderMapper::status(null, 'AUTHORIZED', 'UNFULFILLED'));
        self::assertSame('refunded', OrderMapper::status('2026-01-01T00:00:00Z', 'REFUNDED', 'UNFULFILLED'));
        self::assertSame('cancelled', OrderMapper::status('2026-01-01T00:00:00Z', 'PAID', 'UNFULFILLED'));
        self::assertSame('pending', OrderMapper::status(null, null, 'UNFULFILLED'));
    }

    public function testDraftOrders(): void
    {
        $node = $this->nodes(Kind::DraftOrder)[0];
        $draft = Values::of((new DraftOrderMapper())->map($node) ?? self::fail('expected a desired state'));

        self::assertSame('pending', $draft->string('status'));
        self::assertSame('Custom fitting', $draft->string('customer_note'));

        $completed = new Node(['status' => 'COMPLETED'] + $node->raw());
        self::assertNull((new DraftOrderMapper())->map($completed));
    }

    public function testContent(): void
    {
        [$about, $guide] = $this->mapAll(Kind::Page, new PageMapper());
        self::assertSame(['title' => 'About Fixture Boutique', 'description' => 'Our story.'], Values::of($about)->seo());
        self::assertSame('draft', Values::of($guide)->string('status'));
        self::assertSame('2026-07-02T10:00:00Z', Values::of($guide)->string('published_at'));

        self::assertSame(['/blogs/news'], $this->mapAll(Kind::Blog, new BlogMapper())[0]->legacyPaths);

        $article = $this->mapAll(Kind::Article, new ArticleMapper())[0];
        self::assertSame(['/blogs/news/fall-arrivals'], $article->legacyPaths);
        self::assertSame('Jamie', Values::of($article)->string('author'));

        [$kind, $spam] = $this->mapAll(Kind::Comment, new CommentMapper());
        self::assertSame('approve', Values::of($kind)->string('status'));
        self::assertSame('rae@example.com', Values::of($kind)->string('author_email'));
        self::assertSame('spam', Values::of($spam)->string('status'));
    }

    public function testNavigationAndRedirects(): void
    {
        $menu = Values::of($this->mapAll(Kind::Menu, new MenuMapper())[0]);
        self::assertSame('gid://shopify/Product/301', $menu->records('items')[1]->records('children')[0]->string('resource_gid'));

        $redirect = $this->mapAll(Kind::UrlRedirect, new UrlRedirectMapper())[0];
        self::assertSame(['/old-scarf'], $redirect->legacyPaths);
        self::assertSame('/products/silk-scarf', $redirect->redirectTarget);
    }

    public function testShipping(): void
    {
        $desired = $this->mapAll(Kind::DeliveryProfile, new DeliveryProfileMapper())[0];
        $zone = Values::of($desired)->records('zones')[0];

        self::assertSame(['CA:AB', 'CA:BC'], $zone->strings('locations'));
        self::assertSame('flat_rate', $zone->records('methods')[0]->string('type'));
        self::assertSame('100', $zone->records('methods')[1]->string('minimum_amount'));
        self::assertSame([], $zone->records('methods')[1]->records('bands'));
        self::assertCount(3, $zone->records('methods'));
        $heavy = $zone->records('methods')[2];
        self::assertSame(['banded', '25'], [$heavy->string('type'), $heavy->string('cost')]);
        self::assertSame([['by' => 'weight', 'limit' => 'from', 'value' => '5', 'unit' => 'kg']], $heavy->raw('bands'));
        self::assertSame([], $desired->warnings);
    }

    /** @return list<Desired> */
    private function mapAll(Kind $kind, Mapper $mapper): array
    {
        return array_map(static fn(Node $node): Desired => $mapper->map($node) ?? self::fail('expected a desired state'), $this->nodes($kind));
    }

    /** @return list<Node> */
    private function nodes(Kind $kind): array
    {
        return $this->reader()->page($kind, null, null, '')->nodes;
    }

    private function values(Mapper $mapper, Node $node): Values
    {
        return Values::of($mapper->map($node) ?? self::fail('expected a desired state'));
    }

    private function reader(): Reader
    {
        $transport = new ScriptedTransport(new ShopifyResponder('v1'));

        return new Reader(new GraphQlClient(Connection::forStore('fixture.myshopify.com'), QueryLibrary::bundled(), new ShopifyTokenAuthorizer('t'), $transport, new RecordingSleeper()));
    }
}
