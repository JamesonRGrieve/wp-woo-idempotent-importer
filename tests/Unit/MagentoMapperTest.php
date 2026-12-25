<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\B2bContract;
use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\LocationStockContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\PairTranslationMapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Magento\MagentoReader;
use IdempotentImporter\Source\Magento\Mapping\CartMapper;
use IdempotentImporter\Source\Magento\Mapping\CategoryMapper;
use IdempotentImporter\Source\Magento\Mapping\CustomerMapper;
use IdempotentImporter\Source\Magento\Mapping\DiscountMapper;
use IdempotentImporter\Source\Magento\Mapping\Fields;
use IdempotentImporter\Source\Magento\Mapping\GroupPrices;
use IdempotentImporter\Source\Magento\Mapping\OrderMapper;
use IdempotentImporter\Source\Magento\Mapping\PageMapper;
use IdempotentImporter\Source\Magento\Mapping\ProductMapper;
use IdempotentImporter\Source\Magento\Mapping\ReturnMapper;
use IdempotentImporter\Source\Magento\Mapping\ShopMapper;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;

final class MagentoMapperTest extends TestCase
{
    private const MEDIA = 'http://magento-fake:8080/media/';

    public function testShop(): void
    {
        $shop = Values::of((new ShopMapper())->map($this->reader('v1')->shop()));

        self::assertSame('Harbourside Goods', $shop->string('name'), "the store group's name, not the store view's");
        self::assertNull($shop->nullableString('email'), "Magento's REST API doesn't expose the store email");
        self::assertSame('CAD', $shop->string('currency'));
        self::assertSame('kg', $shop->nullableString('weight_unit'), 'kgs → kg');
        self::assertSame('America/Vancouver', $shop->nullableString('timezone'));
        self::assertNull($shop->raw('prices_include_tax'));
        self::assertNull($shop->record('address'));
        self::assertSame('en_CA', $shop->record('store')?->nullableString('locale'), 'kept as meta');
        self::assertSame([], $shop->records('policies'));
    }

    public function testWeightUnits(): void
    {
        self::assertSame('kg', Fields::weightUnit('KGS'));
        self::assertSame('lbs', Fields::weightUnit('lbs'));
        self::assertNull(Fields::weightUnit('stone'));
        self::assertNull(Fields::weightUnit(null));
    }

    public function testCategories(): void
    {
        $desired = $this->desired('v1', Kind::Collection, new CategoryMapper());
        [$galley, $outerwear, $rain] = array_map(Values::of(...), $desired);

        self::assertSame('Galley', $galley->string('name'));
        self::assertSame('galley', $galley->string('slug'), 'the url key');
        self::assertSame('<p>Cookware for the galley and the camp stove.</p>', $galley->nullableString('description_html'));
        self::assertSame(['url' => 'http://magento-fake:8080/media/catalog/category/galley.png', 'alt' => null], $galley->record('image')?->all(), 'a store path on the store URL');
        self::assertSame(['title' => 'Galley | Harbourside Goods', 'description' => 'Copper and enamel cookware.'], $galley->seo());
        self::assertNull($galley->nullableString('parent_gid'), 'directly under the store root');
        self::assertSame(['/galley.html'], $desired[0]->legacyPaths);
        self::assertNull($outerwear->record('image'));
        self::assertSame('gid://magento/Category/4', $rain->nullableString('parent_gid'));
        self::assertSame(['/outerwear/rain-jackets.html'], $desired[2]->legacyPaths, 'the url path');
        self::assertSame(['display_mode' => 'PRODUCTS', 'is_anchor' => '1'], $rain->raw('attributes'), 'the other attributes as meta, without the volatile child count');
    }

    public function testProducts(): void
    {
        $nodes = $this->nodes('v1', Kind::Product);
        $mapper = new ProductMapper(false);
        $kettleDesired = $mapper->map($nodes[0]) ?? self::fail('the kettle is mapped');
        $kettle = Values::of($kettleDesired);

        self::assertSame('Copper kettle', $kettle->string('title'));
        self::assertSame('copper-kettle', $kettle->string('slug'));
        self::assertSame('<p>A hand-hammered copper kettle.</p>', $kettle->string('description_html'));
        self::assertSame('publish', $kettle->string('status'));
        self::assertSame('visible', $kettle->string('catalog_visibility'), 'catalog, search → visible');
        self::assertSame('2026-09-01T09:00:00Z', $kettle->nullableString('created_at'), 'Magento times are UTC');
        self::assertSame(['gid://magento/Category/3'], $kettle->strings('collections'), 'the store root category is left out');
        self::assertSame([
            ['url' => self::MEDIA . 'catalog/product/c/o/copper-kettle.png', 'alt' => 'Copper kettle'],
            ['url' => self::MEDIA . 'catalog/product/c/o/copper-kettle-side.png', 'alt' => 'Side view'],
        ], $kettle->raw('images'), 'the base image first, then by position; a disabled image left out');
        self::assertSame(['/copper-kettle.html'], $kettleDesired->legacyPaths);
        self::assertSame(['title' => 'Copper kettle | Harbourside Goods', 'description' => 'A copper kettle for the stove.'], $kettle->seo());
        self::assertTrue($kettle->bool('simple'));
        self::assertSame(['tax_class_id' => '2', 'country_of_manufacture' => 'CA', 'options_container' => 'container2'], $kettle->raw('custom_attributes'));
        $base = $kettle->records('variants')[0];
        self::assertSame('gid://magento/Variant/11', $base->string('gid'));
        self::assertSame('MAG-KETTLE-1', $base->nullableString('sku'));
        self::assertSame('89.99', $base->string('regular_price'), 'a JSON number, exactly');
        self::assertSame('79.99', $base->nullableString('sale_price'), 'the special price');
        self::assertSame('41.5', $base->nullableString('cost'));
        self::assertSame(['value' => '1.4', 'unit' => 'kg'], $base->record('weight')?->all());
        self::assertTrue($base->bool('manage_stock'), "the configuration's default: stock managed");
        self::assertSame(12, $base->nullableInt('stock_quantity'), "what the website's sources have, not the default source's stock item alone");
        self::assertSame([
            LocationStockContract::level('default', 'Default Source', 7, true),
            LocationStockContract::level('pier_9', 'Pier 9 warehouse', 5, true),
            LocationStockContract::level('showroom', 'Showroom', 2, false),
        ], $base->raw('location_stock'));
        self::assertFalse($base->bool('backorders'));
        self::assertTrue($base->bool('taxable'));
        self::assertFalse($base->bool('virtual'));
        self::assertSame('CA', $base->nullableString('origin_country'));
        self::assertSame([], $kettleDesired->warnings);

        $jacket = Values::of($mapper->map($nodes[1]) ?? self::fail('the jacket is mapped'));
        self::assertFalse($jacket->bool('simple'));
        self::assertSame([['name' => 'Colour', 'position' => 1, 'values' => ['Red', 'Navy']]], $jacket->raw('attributes'), "the option labels of the child products' values");
        self::assertSame(['gid://magento/Category/4', 'gid://magento/Category/5'], $jacket->strings('collections'));
        [$red, $navy] = $jacket->records('variants');
        self::assertSame('gid://magento/Variant/121', $red->string('gid'));
        self::assertSame(['Colour' => 'Red'], $red->stringMap('options'));
        self::assertSame('Red', $red->string('title'));
        self::assertSame('MAG-JACKET-RED', $red->nullableString('sku'));
        self::assertSame('149', $red->string('regular_price'));
        self::assertSame(4, $red->nullableInt('stock_quantity'));
        self::assertSame(['value' => '0.9', 'unit' => 'kg'], $red->record('weight')?->all());
        self::assertNull($red->nullableString('image'));
        self::assertSame('159.5', $navy->string('regular_price'));
        self::assertSame(0, $navy->nullableInt('stock_quantity'));
        self::assertSame(self::MEDIA . 'catalog/product/s/t/storm-shell-navy.png', $navy->nullableString('image'));
        self::assertSame([121, 122], array_keys($jacket->record('variant_details')?->all() ?? []), "each child's details as meta");

        self::assertSame('private', Values::of($mapper->map($nodes[2]) ?? self::fail('the apron is mapped'))->string('status'), 'a disabled product is kept, private');

        $printDesired = $mapper->map($nodes[3]) ?? self::fail('the print is mapped');
        $print = Values::of($printDesired)->records('variants')[0];
        self::assertTrue($print->bool('virtual'), 'downloadable → virtual');
        self::assertFalse($print->bool('manage_stock'), 'its own stock setting: not managed');
        self::assertNull($print->nullableInt('stock_quantity'));
        self::assertNull($print->record('weight'));
        self::assertSame(['"Tide chart print" is downloadable; its files aren\'t mirrored (its links are meta).'], $printDesired->warnings);

        $set = Values::of($mapper->map($nodes[4]) ?? self::fail('the bundle is mapped'));
        self::assertTrue($set->bool('simple'), 'a bundle is a simple product');
        self::assertFalse($set->records('variants')[0]->bool('manage_stock'), "a bundle's stock is its items'");
        self::assertSame([
            'items' => [
                ['variant_gid' => null, 'sku' => 'MAG-KETTLE-1', 'quantity' => 2, 'optional' => false],
                ['variant_gid' => null, 'sku' => 'MAG-APRON-1', 'quantity' => 1, 'optional' => true],
            ],
            'pricing' => 'sum',
            'discount' => 0.0,
        ], $set->raw('bundle'), 'a dynamic-price bundle: its items by SKU, the optional option optional');
        self::assertNull(Values::of($kettleDesired)->raw('bundle'));
    }

    public function testBundlesWithAChoiceOfProductsAreComposites(): void
    {
        $link = static fn(string $sku, int $position, mixed ...$more): array => ['sku' => $sku, 'qty' => 1, 'position' => $position, 'is_default' => false, 'price' => 0, 'price_type' => 0, 'can_change_quantity' => 0, ...$more];
        $option = static fn(int $id, string $type, string $title, bool $required, mixed ...$links): array => ['option_id' => $id, 'title' => $title, 'required' => $required, 'type' => $type, 'position' => $id, 'product_links' => array_values($links)];
        /** @param list<string> $skus */
        $slot = static fn(string $key, string $title, array $skus, ?string $default, int $quantity, bool $optional): array => ['key' => $key, 'title' => $title, 'skus' => $skus, 'default' => $default, 'quantity' => $quantity, 'optional' => $optional, 'discount' => 20.0];

        $mapped = $this->bundle([
            $option(2, 'checkbox', 'Extras', true, $link('CUP', 1, can_change_quantity: 1), $link('TIN', 2, is_default: true)),
            $option(1, 'select', 'Kettle', true, $link('KETTLE-B', 2, qty: 2, is_default: true), $link('KETTLE-A', 1, qty: 2)),
            $option(3, 'radio', 'Blanket', false, $link('BLANKET', 1)),
        ], ['special_price' => '80']);
        $product = Values::of($mapped);

        self::assertNull($product->raw('bundle'));
        self::assertSame(['components' => [
            $slot('option-1', 'Kettle', ['KETTLE-A', 'KETTLE-B'], 'KETTLE-B', 2, false),
            $slot('option-2-0', 'Extras: CUP', ['CUP'], null, 1, true),
            $slot('option-2-1', 'Extras: TIN', ['TIN'], 'TIN', 1, true),
            $slot('option-3', 'Blanket', ['BLANKET'], null, 1, true),
        ], 'pricing' => 'per_item'], $product->raw('composite'));
        self::assertSame('0', $product->records('variants')[0]->string('regular_price'), 'its products price it');
        self::assertNull($product->records('variants')[0]->nullableString('sale_price'), 'its special price is a percentage off them');
        self::assertCount(2, array_filter($mapped->warnings, static fn(string $warning): bool => str_contains($warning, '"Extras"')));

        $fixed = Values::of($this->bundle([$option(1, 'select', 'Kettle', true, $link('KETTLE-A', 1), $link('KETTLE-B', 2))], ['price_type' => '1', 'special_price' => '80'], 160));
        self::assertSame('fixed', $fixed->record('composite')?->string('pricing'));
        self::assertSame('160', $fixed->records('variants')[0]->string('regular_price'));
        self::assertSame('128', $fixed->records('variants')[0]->nullableString('sale_price'), '80% of its price, not 80');
    }

    public function testBundlesWooCommerceWouldSellWrongAreUnsupported(): void
    {
        /** @param array<string, mixed> ...$links */
        $option = static fn(array ...$links): array => ['option_id' => 1, 'title' => 'Kettle', 'required' => true, 'type' => 'select', 'position' => 1, 'product_links' => array_values($links)];
        foreach ([
            'charges extra' => [$option(['sku' => 'A', 'qty' => 1, 'price' => 5]), ['price_type' => '1']],
            'different quantities' => [$option(['sku' => 'A', 'qty' => 1], ['sku' => 'B', 'qty' => 2]), []],
            'has no products' => [$option(), []],
        ] as $message => [$options, $attributes]) {
            try {
                $this->bundle([$options], $attributes);
                self::fail($message);
            } catch (Unsupported $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    /**
     * The fixture's bundle with these options, attributes and price.
     *
     * @param list<array<string, mixed>> $options
     * @param array<string, string> $attributes
     */
    private function bundle(array $options, array $attributes, int $price = 0): Desired
    {
        $raw = $this->nodes('v1', Kind::Product)[4]->raw();
        self::assertIsArray($raw['extension_attributes']);
        $custom = array_map(static fn(string $code, string $value): array => ['attribute_code' => $code, 'value' => $value], array_keys($attributes), $attributes);

        return (new ProductMapper(false))->map(new Node([
            ...$raw,
            'price' => $price,
            'custom_attributes' => $custom,
            'extension_attributes' => [...$raw['extension_attributes'], 'bundle_product_options' => $options],
        ])) ?? self::fail('the bundle is mapped');
    }

    public function testProductsElsewhereAndChangedProducts(): void
    {
        $kettle = $this->nodes('v1', Kind::Product)[0];
        $raw = $kettle->raw();
        self::assertIsArray($raw['extension_attributes']);
        $raw['extension_attributes']['website_ids'] = [2];

        self::assertNull((new ProductMapper(false))->map(new Node($raw)), "a product not on the store's website maps to nothing");

        $v2 = $this->nodes('v2', Kind::Product);
        self::assertSame(['gid://magento/Product/11', 'gid://magento/Product/12', 'gid://magento/Product/14', 'gid://magento/Product/15'], array_map(static fn(Node $node): string => $node->id(), $v2), 'the apron was deleted');
        self::assertSame('94.99', Values::of((new ProductMapper(false))->map($v2[0]) ?? self::fail('mapped'))->records('variants')[0]->string('regular_price'));
    }

    public function testCustomOptions(): void
    {
        $option = static fn(int $id, string $type, string $title, mixed ...$more): array => ['product_sku' => 'KETTLE', 'option_id' => $id, 'type' => $type, 'title' => $title, 'sort_order' => $id, 'is_require' => false, ...$more];
        $kettle = $this->nodes('v1', Kind::Product)[0];
        $mapped = (new ProductMapper(false))->map(new Node([...$kettle->raw(), 'options' => [
            $option(2, 'area', 'Card', price: 0, price_type: 'fixed', max_characters: 0),
            $option(1, 'field', 'Engraving', is_require: true, price: 5, price_type: 'percent', max_characters: 20),
            $option(3, 'multiple', 'Extras', values: [
                ['title' => 'Trivet', 'sort_order' => 2, 'price' => 8, 'price_type' => 'fixed'],
                ['title' => 'Polish', 'sort_order' => 1, 'price' => 3.5, 'price_type' => 'percent'],
            ]),
            $option(4, 'date_time', 'Deliver at', price: 1, price_type: 'fixed'),
            $option(5, 'time', 'Call at'),
        ]], $kettle->id()));
        self::assertNotNull($mapped);

        self::assertSame([
            ['Engraving', 'text', true, '5', 'percent', 20, []],
            ['Card', 'textarea', false, '0', 'flat', null, []],
            ['Extras', 'checkboxes', false, '0', 'flat', null, ['Polish 3.5 percent', 'Trivet 8 flat']],
            ['Deliver at', 'date', false, '1', 'flat', null, []],
        ], self::options($mapped));
        self::assertSame('option-1', Values::of($mapped)->records('product_options')[0]->string('key'));
        self::assertCount(2, array_filter($mapped->warnings, static fn(string $warning): bool => str_contains($warning, 'Deliver at') || str_contains($warning, 'Call at')));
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

    public function testCustomers(): void
    {
        [$maeve, $oskar] = $this->mapAll('v1', Kind::Customer, new CustomerMapper());

        self::assertSame('maeve@example.com', $maeve->nullableString('email'), 'lower-cased');
        self::assertSame('magento-41', $maeve->string('username'));
        self::assertSame('Maeve', $maeve->nullableString('first_name'));
        self::assertSame('Doucet', $maeve->nullableString('last_name'));
        self::assertSame('+1 250-555-0141', $maeve->nullableString('phone'), "the billing address's phone");
        self::assertSame('2026-09-01T09:00:00Z', $maeve->nullableString('created_at'));
        $billing = [
            'first_name' => 'Maeve', 'last_name' => 'Doucet', 'address_1' => '12 Wharf Street', 'address_2' => 'Unit 3',
            'city' => 'Victoria', 'state' => 'BC', 'postcode' => 'V8W 1T3', 'country' => 'CA', 'phone' => '+1 250-555-0141',
        ];
        self::assertSame($billing, $maeve->record('billing')?->all(), 'the default billing address, the region by its code');
        self::assertSame($billing, $maeve->record('shipping')?->all());
        self::assertSame(1, $maeve->record('customer')?->int('group_id'));
        self::assertNull($oskar->record('billing'), 'no addresses');
        self::assertNull($oskar->nullableString('phone'));
        self::assertNull($maeve->record('b2b_group'), "in the store's default group");
        self::assertSame(B2bContract::group('gid://magento/CustomerGroup/2', 'Wholesale', prices: [
            ['product_gid' => 'gid://magento/Product/11', 'price' => 70.0],
            ['variant_gid' => 'gid://magento/Variant/122', 'price' => 119.625],
        ], catalogProducts: ['gid://magento/Product/11', 'gid://magento/Product/12']), $oskar->record('b2b_group')?->all(), 'the price of one, a fixed one and a percentage off, not what ten cost; and the products of its shared catalog');
        self::assertNull($maeve->record('b2b_company'));
        self::assertSame(B2bContract::company('gid://magento/Company/5', 'Lind Outfitters', '123456789RT0001', [
            'company' => 'Lind Outfitters', 'address_1' => '40 Quay Road', 'city' => 'Nanaimo', 'state' => 'British Columbia', 'postcode' => 'V9R 5B6', 'country' => 'CA', 'phone' => '+1 250-555-0160',
        ]), $oskar->record('b2b_company')?->all());
        self::assertCount(3, $this->mapAll('v2', Kind::Customer, new CustomerMapper()), 'a new customer');
    }

    public function testDiscounts(): void
    {
        $mapper = new DiscountMapper();
        $rules = $this->nodes('v1', Kind::Discount);

        $welcome = Values::of($mapper->map($rules[0]) ?? self::fail('mapped'));
        self::assertSame(['MAG-WELCOME5'], $welcome->strings('codes'));
        self::assertSame('fixed_cart', $welcome->string('discount_type'));
        self::assertSame('5', $welcome->string('amount'));
        self::assertSame('50', $welcome->nullableString('minimum_subtotal'), 'a subtotal of at least 50');
        self::assertTrue($welcome->bool('once_per_customer'));
        self::assertNull($welcome->nullableInt('usage_limit'), 'unlimited');
        self::assertSame('2026-09-01T07:00:00Z', $welcome->string('starts_at'), "no from date: its coupon's creation");
        self::assertNull($welcome->nullableString('expires_at'));

        $fall = Values::of($mapper->map($rules[1]) ?? self::fail('mapped'));
        self::assertSame('percent', $fall->string('discount_type'));
        self::assertSame('15', $fall->string('amount'));
        self::assertSame(100, $fall->nullableInt('usage_limit'));
        self::assertFalse($fall->bool('once_per_customer'));
        self::assertSame('2026-09-01T07:00:00Z', $fall->string('starts_at'), 'the from date at midnight in Vancouver (PDT)');
        self::assertSame('2026-10-31T07:00:00Z', $fall->nullableString('expires_at'), 'the end of the to date in Vancouver');

        $shipping = Values::of($mapper->map($rules[2]) ?? self::fail('mapped'));
        self::assertTrue($shipping->bool('free_shipping'), 'free shipping for the whole cart');
        self::assertSame('0', $shipping->string('amount'));

        try {
            $mapper->map($rules[4]);
            self::fail('a rule that applies only to some items');
        } catch (Unsupported $e) {
            self::assertStringContainsString('only to some items', $e->getMessage());
        }
        self::assertNull($mapper->map($rules[5]), 'an inactive rule retires its coupons');
    }

    public function testARuleWithoutACouponIsADiscountRule(): void
    {
        $outerwear = Values::of((new DiscountMapper())->map($this->nodes('v1', Kind::Discount)[3]) ?? self::fail('mapped'));

        self::assertSame([], $outerwear->strings('codes'), 'no coupon');
        self::assertSame(
            [DiscountRuleContract::rule('Outerwear autumn sale', DiscountRuleContract::PRODUCT, DiscountRuleContract::PERCENT, 10.0)],
            array_map(static fn(Values $rule): array => $rule->all(), $outerwear->records('rules')),
            '10% off every item, for everyone, with no dates',
        );
    }

    public function testACouponUsableSeveralTimesPerCustomerIsARuleRedeemedByItsCode(): void
    {
        $raw = $this->nodes('v1', Kind::Discount)[2]->raw();
        $coupons = $raw['coupons'];
        self::assertIsArray($coupons);
        self::assertIsArray($coupons[0]);
        $coupon = [...$coupons[0], 'usage_per_customer' => 3];
        $rules = Values::of((new DiscountMapper())->map(new Node([...$raw, 'uses_per_customer' => 3, 'stop_rules_processing' => true, 'coupons' => [$coupon]])) ?? self::fail('mapped'))->records('rules');

        self::assertCount(2, $rules, 'its discount, and free shipping for the cart');
        self::assertSame('MAG-SHIPFREE', $rules[0]->nullableString('code'));
        self::assertSame(3, $rules[0]->int('customer_limit'));
        self::assertTrue($rules[0]->bool('exclusive'), 'discard subsequent rules');
        self::assertSame(DiscountRuleContract::SHIPPING, $rules[1]->string('effect'));
        self::assertSame(100.0, $rules[1]->raw('value'));
    }

    public function testDiscountsWooCommerceCannotApply(): void
    {
        $raw = $this->nodes('v1', Kind::Discount)[0]->raw();
        $cases = [
            'customer groups' => ['customer_group_ids' => [1]],
            'times per customer, so it is a discount rule' => ['uses_per_customer' => 3, 'coupons' => []],
            'caps or steps' => ['discount_qty' => 2],
            'discounts shipping' => ['apply_to_shipping' => true],
            'ships some items free' => ['simple_free_shipping' => '1'],
            'buy_x_get_y' => ['simple_action' => 'buy_x_get_y'],
        ];
        foreach ($cases as $why => $change) {
            try {
                (new DiscountMapper())->map(new Node([...$raw, ...$change]));
                self::fail($why);
            } catch (Unsupported $e) {
                self::assertStringContainsString($why, $e->getMessage());
            }
        }
        self::assertNull((new DiscountMapper())->map(new Node([...$raw, 'website_ids' => [2]])), 'a rule for another website');
    }

    public function testOrders(): void
    {
        [$paid, $pending] = $this->mapAll('v1', Kind::Order, new OrderMapper());

        self::assertSame('#000000501', $paid->string('name'));
        self::assertSame('2026-09-03T14:00:00Z', $paid->string('created_at'));
        self::assertSame('CAD', $paid->string('currency'));
        self::assertSame('completed', $paid->string('status'));
        self::assertSame('gid://magento/Customer/41', $paid->nullableString('customer_gid'));
        self::assertSame('maeve@example.com', $paid->nullableString('email'));
        self::assertSame('258.82', $paid->string('total'));
        self::assertSame('12.33', $paid->string('tax_total'));
        self::assertSame('12', $paid->string('shipping_total'));
        self::assertSame('5', $paid->string('discount_total'), "Magento's negative discount as an amount");
        self::assertSame(['MAG-WELCOME5'], $paid->strings('coupons'));
        self::assertSame('Check / Money order', $paid->nullableString('payment_method_title'));
        self::assertSame('2026-09-03T14:00:00Z', $paid->nullableString('processed_at'));
        self::assertSame('2026-09-04T16:00:00Z', $paid->nullableString('closed_at'), 'its shipment');
        self::assertSame('Victoria', $paid->record('shipping')?->nullableString('city'));
        [$kettle, $jacket] = $paid->records('line_items');
        self::assertCount(2, $paid->records('line_items'), "the configurable product's child line is merged into its line");
        self::assertSame('gid://magento/Product/11', $kettle->nullableString('product_gid'));
        self::assertSame('gid://magento/Variant/11', $kettle->nullableString('variant_gid'));
        self::assertSame('79.99', $kettle->string('subtotal'));
        self::assertSame('78.32', $kettle->string('total'), 'after its share of the discount');
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'amount' => '3.92']], $kettle->raw('taxes'));
        self::assertSame('gid://magento/Product/12', $jacket->nullableString('product_gid'));
        self::assertSame('MAG-JACKET-NAVY', $jacket->nullableString('sku'));
        self::assertSame(1, $jacket->int('quantity'));
        self::assertSame('156.17', $jacket->string('total'));
        $variants = Values::of((new ProductMapper(false))->map($this->nodes('v1', Kind::Product)[1]) ?? self::fail('mapped'))->records('variants');
        self::assertSame($variants[1]->string('gid'), $jacket->nullableString('variant_gid'), 'the line names the variation the product mapper made for the navy child');
        self::assertSame([[
            'title' => 'Flat Rate - Fixed', 'code' => 'flatrate_flatrate', 'source' => 'magento', 'total' => '12',
            'taxes' => [['title' => 'GST', 'rate' => '0.05', 'amount' => '0.6']],
        ]], $paid->raw('shipping_lines'));
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'order_amount' => null]], $paid->raw('tax_lines'));
        self::assertSame(
            ['Magento shipment 000000801: Canada Post LM987654321CA', 'Left at the side door.'],
            array_map(static fn(Values $note): string => $note->string('message'), $paid->records('notes')),
        );
        self::assertSame([['LM987654321CA', 'Canada Post']], array_map(static fn(Values $parcel): array => [$parcel->string('number'), $parcel->nullableString('carrier')], $paid->records('tracking')), 'what the customer follows the parcel with');
        self::assertSame('complete', $paid->record('order')?->nullableString('state'));

        self::assertSame('pending', $pending->string('status'), 'new → pending');
        self::assertNull($pending->nullableString('customer_gid'), 'a guest');
        self::assertNull($pending->nullableString('processed_at'), 'unpaid');
        self::assertNull($pending->nullableString('closed_at'));
        self::assertSame('178.48', $pending->string('total'));
        self::assertSame(2, $pending->records('line_items')[0]->int('quantity'), 'a JSON number quantity');
    }

    public function testStoredValuePaysForAnOrderAndDoesNotShrinkIt(): void
    {
        $order = $this->nodes('v1', Kind::Order)[1];
        $extension = $order->child('extension_attributes')?->raw() ?? [];
        $paid = new Node([
            ...$order->raw(),
            'grand_total' => 108.48,
            'extension_attributes' => [...$extension, 'gift_cards_amount' => 50, 'customer_balance_amount' => 15.5, 'reward_currency_amount' => 4.5],
        ], $order->id());

        $mapped = Values::of((new OrderMapper())->map($paid));

        self::assertSame('178.48', $mapped->string('total'));
        self::assertSame(50, $mapped->record('order')?->raw('gift_cards_amount'), 'what paid it is kept with the order');
    }

    public function testRefundsAndNewOrders(): void
    {
        [$refunded, , $new] = $this->mapAll('v2', Kind::Order, new OrderMapper());

        self::assertSame('completed', $refunded->string('status'), 'a partly refunded order keeps its state');
        self::assertSame([[
            'gid' => 'gid://magento/CreditMemo/901', 'created_at' => '2026-09-08T11:00:00Z', 'note' => 'Dented lid: partial refund.',
            'amount' => '10', 'lines' => [],
        ]], $refunded->raw('refunds'), 'an adjustment refund returns no items');
        self::assertCount(3, $refunded->records('notes'), 'the refund comment too');
        self::assertSame('processing', $new->string('status'));
        self::assertSame('gid://magento/Customer/43', $new->nullableString('customer_gid'));
        self::assertSame('gid://magento/Variant/121', $new->records('line_items')[0]->nullableString('variant_gid'));
    }

    public function testOrderStates(): void
    {
        $expected = [
            'new' => 'pending', 'pending_payment' => 'pending', 'payment_review' => 'on-hold', 'holded' => 'on-hold',
            'processing' => 'processing', 'complete' => 'completed', 'closed' => 'refunded', 'canceled' => 'cancelled',
            'unknown' => 'pending',
        ];
        foreach ($expected as $state => $status) {
            self::assertSame($status, OrderMapper::status($state), $state);
        }
    }

    public function testPages(): void
    {
        $desired = $this->desired('v1', Kind::Page, new PageMapper());
        [$home, $about, $cookies] = array_map(Values::of(...), $desired);

        self::assertSame('Home page', $home->string('title'));
        self::assertSame('home', $home->string('slug'));
        self::assertSame([], $desired[0]->legacyPaths, 'the home page is the store root');
        self::assertSame('our-story', $about->string('slug'), "the identifier's last segment");
        self::assertSame("<p>Outfitting Victoria's harbour since 2015.</p>", $about->string('content_html'));
        self::assertSame('publish', $about->string('status'));
        self::assertSame('2026-09-01T08:00:00Z', $about->nullableString('published_at'));
        self::assertSame(['title' => 'Our story | Harbourside', 'description' => 'Our story at Harbourside Goods.'], $about->seo());
        self::assertSame(['/company/our-story'], $desired[1]->legacyPaths);
        self::assertSame('draft', $cookies->string('status'), 'an inactive page');
        self::assertCount(4, $this->mapAll('v2', Kind::Page, new PageMapper()), 'a new page');
    }

    public function testMoneyQuantitiesAndDatesAreExact(): void
    {
        $node = new Node(['a' => 19.99, 'b' => 0.1, 'c' => -5, 'd' => 2.0, 'e' => 1.5, 'z' => 0]);

        self::assertSame('19.99', Fields::decimalOrZero($node, 'a'));
        self::assertSame('0.1', Fields::decimalOrZero($node, 'b'));
        self::assertSame('5', Fields::magnitude(Fields::decimalOrZero($node, 'c')));
        self::assertSame('0', Fields::decimalOrZero($node, 'missing'));
        self::assertNull(Fields::setAmount($node, 'z'));
        self::assertSame(2, Fields::quantity($node, 'd'));
        self::assertSame('2026-03-08T08:00:00Z', Fields::dayStart('2026-03-08', 'America/Vancouver'));
        self::assertSame('2026-03-09T07:00:00Z', Fields::dayStart('2026-03-08', 'America/Vancouver', 1), 'across the DST change');
        self::assertNull(Fields::dayStart(null, 'UTC'));
        self::assertSame('/a/b.html', Fields::legacyPath('a/b'));
        self::assertSame(self::MEDIA . 'catalog/product/k/e/kettle.png', Fields::productMediaUrl(self::MEDIA, '/k/e/kettle.png'));
        $this->expectException(Unsupported::class);
        Fields::quantity($node, 'e');
    }

    /** @return list<Values> */
    private function mapAll(string $state, Kind $kind, Mapper $mapper): array
    {
        return array_map(Values::of(...), $this->desired($state, $kind, $mapper));
    }

    public function testTranslations(): void
    {
        $categories = array_map((new PairTranslationMapper(Kind::CollectionTranslation, new CategoryMapper()))->map(...), $this->nodes('v1', Kind::CollectionTranslation));
        self::assertCount(3, $categories);
        self::assertSame(['Cuisine', 'cuisine-fr-ca', 'en_CA', 'fr_CA'], [$categories[0]?->fields['name'], $categories[0]?->fields['slug'], $categories[0]?->fields['from'], $categories[0]?->fields['language']]);
        self::assertNull($categories[1], 'a category the other store view has no words of its own for has no translation');

        $mapper = new PairTranslationMapper(Kind::ProductTranslation, new ProductMapper(false));
        $products = [];
        foreach ($this->nodes('v1', Kind::ProductTranslation) as $node) {
            $products[$node->id()] = $mapper->map($node);
        }
        $kettle = $products['gid://magento/Product/11@fr_CA'];
        self::assertSame(['Bouilloire en cuivre', 'bouilloire-en-cuivre', 'gid://magento/Product/11'], [$kettle?->fields['name'], $kettle?->fields['slug'], $kettle?->fields['of']]);
        $jacket = $products['gid://magento/Product/12@fr_CA'];
        self::assertSame([['Red' => 'Rouge', 'Navy' => 'Marine']], array_values((array) $jacket?->fields['options']), 'its colours alone are translated');
        self::assertNull($products['gid://magento/Product/13@fr_CA']);
    }

    public function testAGroupPriceIsListedOnlyWhereItIsLessThanEverybodysAndTheProductIsMirrored(): void
    {
        $products = [
            [],
            ['custom_attributes' => [['attribute_code' => 'special_price', 'value' => '12']]],
            ['visibility' => 1],
            ['type_id' => 'grouped'],
            ['extension_attributes' => ['website_ids' => [2]]],
            ['tier_prices' => [['customer_group_id' => 2, 'qty' => 1, 'value' => 15, 'extension_attributes' => ['website_id' => 2]]]],
        ];
        $nodes = [];
        foreach ($products as $index => $of) {
            $nodes[] = new Node(['id' => $index + 1, 'type_id' => 'simple', 'status' => 1, 'visibility' => 4, 'price' => 20, 'custom_attributes' => [], 'extension_attributes' => ['website_ids' => [1]], 'tier_prices' => [['customer_group_id' => 2, 'qty' => 1, 'value' => 15]], ...$of], (string) ($index + 1));
        }

        self::assertSame(
            [2 => [['product_gid' => 'gid://magento/Product/1', 'price' => 15.0]]],
            GroupPrices::byGroup($nodes, 1),
            'on sale for less, sold by itself nowhere, of a type not mirrored, and of another website (twice) are left out',
        );
    }

    public function testAnOpenCartNamesWhoLeftItAndWhatIsInIt(): void
    {
        [$left, $anonymous] = $this->nodes('v1', Kind::Cart);
        $mapper = new CartMapper();

        self::assertSame([
            'email' => 'maeve@example.com',
            'first_name' => 'Maeve',
            'last_name' => 'Doucet',
            'phone' => '+1 250-555-0141',
            'currency' => 'CAD',
            'updated_at' => '2026-09-03T10:20:00Z',
            'lines' => [
                ['sku' => 'MAG-KETTLE-1', 'quantity' => 2, 'unit_price' => '89.99'],
                ['sku' => 'MAG-JACKET-RED', 'quantity' => 1, 'unit_price' => '129.5'],
            ],
        ], $mapper->map($left)?->fields);
        self::assertNull($mapper->map($anonymous), 'nobody to name');
        self::assertNull($mapper->map(new Node([...$left->raw(), 'is_active' => false], $left->id())), 'ordered since');
    }

    public function testReturns(): void
    {
        [$return] = $this->nodes('v1', Kind::Return);
        $request = Values::of((new ReturnMapper())->map($return))->record('request');

        self::assertSame(['order_gid' => 'gid://magento/Order/501', 'status' => 'approved', 'items' => [['line_item_gid' => 'gid://magento/OrderItem/1002', 'quantity' => 1]], 'created_at' => '2026-09-02T17:30:00Z'], $request?->all(), "the child's return is of the customer's line");

        $this->expectException(Unsupported::class);
        (new ReturnMapper())->map(new Node([...$return->raw(), 'status' => 'own_status'], $return->id()));
    }

    /** @return list<Desired> */
    private function desired(string $state, Kind $kind, Mapper $mapper): array
    {
        return array_map(
            static fn(Node $node): Desired => $mapper->map($node) ?? self::fail('mapped to nothing'),
            $this->nodes($state, $kind),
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

    private function reader(string $state): MagentoReader
    {
        return MagentoReader::connect('https://shop.magento.test', 'default', 'fixture-access-token', new ScriptedTransport(new FixtureResponder('magento', $state)), new RecordingSleeper());
    }
}
