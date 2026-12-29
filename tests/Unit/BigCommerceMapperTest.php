<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Mapping\Desired;
use IdempotentImporter\Mapping\DiscountRuleContract;
use IdempotentImporter\Mapping\Mapper;
use IdempotentImporter\Mapping\PairTranslationMapper;
use IdempotentImporter\Mapping\Unsupported;
use IdempotentImporter\Mapping\Values;
use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\BigCommerce\BigCommerceReader;
use IdempotentImporter\Source\BigCommerce\Mapping\ArticleMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\BlogMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\CategoryMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\CustomerMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\DiscountMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\Fields;
use IdempotentImporter\Source\BigCommerce\Mapping\OrderMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\PageMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ProductMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ReturnMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ReviewMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\ShopMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\UrlRedirectMapper;
use IdempotentImporter\Source\BigCommerce\Mapping\WishlistMapper;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BigCommerceMapperTest extends TestCase
{
    private const MEDIA = 'http://bigcommerce-fake:8080';

    public function testShop(): void
    {
        $shop = Values::of((new ShopMapper())->map($this->reader('v1')->shop()));

        self::assertSame('Northern Trail Outfitters', $shop->string('name'));
        self::assertSame('orders@northerntrail.example', $shop->nullableString('email'), 'the order email before the admin email');
        self::assertSame('CAD', $shop->string('currency'));
        self::assertSame('kg', $shop->nullableString('weight_unit'), 'KGS → kg');
        self::assertSame('America/Edmonton', $shop->nullableString('timezone'));
        self::assertFalse($shop->bool('prices_include_tax'));
        self::assertNull($shop->record('address'), 'the free-text address leaves WooCommerce\'s address settings alone');
        self::assertSame("200 Trail Road\nCanmore, AB T1W 1A1\nCanada", $shop->record('store')?->nullableString('address'), 'kept as meta');
        self::assertSame([], $shop->records('policies'));
    }

    public function testWeightUnits(): void
    {
        self::assertSame('lbs', Fields::weightUnit('LBS'));
        self::assertSame('lbs', Fields::weightUnit('Pounds'));
        self::assertSame('oz', Fields::weightUnit('Ounces'));
        self::assertSame('g', Fields::weightUnit('Grams'));
        self::assertSame('kg', Fields::weightUnit('KGS'));
        self::assertNull(Fields::weightUnit('Tonnes'), 'WooCommerce has no tonnes');
        self::assertNull(Fields::weightUnit(null));
    }

    public function testCategories(): void
    {
        [$kitchen, $headwear] = $this->mapAll('v1', Kind::Collection, new CategoryMapper());

        self::assertSame('Camp Kitchen', $kitchen->string('name'));
        self::assertSame('camp-kitchen', $kitchen->string('slug'), 'the slug its storefront URL ends in');
        self::assertSame('<p>Everything for cooking outdoors.</p>', $kitchen->nullableString('description_html'));
        self::assertSame(['url' => self::MEDIA . '/img/cat-kitchen.png', 'alt' => null], $kitchen->record('image')?->all());
        self::assertSame(['title' => 'Camp Kitchen | Northern Trail', 'description' => 'Shop camp kitchen.'], $kitchen->seo());
        self::assertNull($kitchen->nullableString('parent_gid'));
        self::assertNull($headwear->record('image'), 'no image URL, no image');
        self::assertSame(['/camp-kitchen'], $this->desired('v1', Kind::Collection, new CategoryMapper())[0]->legacyPaths);
    }

    public function testProducts(): void
    {
        $desired = $this->desired('v1', Kind::Product, new ProductMapper(false));
        [$mug, $toque, $lantern] = array_map(Values::of(...), $desired);

        self::assertSame('Enamel trail mug', $mug->string('title'));
        self::assertSame('enamel-trail-mug', $mug->string('slug'));
        self::assertSame('<p>A tough enamel mug for the trail.</p>', $mug->string('description_html'));
        self::assertSame('publish', $mug->string('status'));
        self::assertSame('2026-09-01T09:00:00Z', $mug->nullableString('created_at'));
        self::assertSame(['gid://bigcommerce/Category/21'], $mug->strings('collections'));
        self::assertSame('Northern Trail', $mug->nullableString('brand'));
        self::assertSame(
            [['url' => self::MEDIA . '/img/mug-zoom.png', 'alt' => 'Enamel trail mug'], ['url' => self::MEDIA . '/img/mug-side-zoom.png', 'alt' => null]],
            $mug->raw('images'),
            'the thumbnail first, then by sort order, at the largest size',
        );
        self::assertSame(['/enamel-trail-mug'], $desired[0]->legacyPaths, 'the old storefront URL redirects');
        self::assertSame([['name' => 'Material', 'value' => 'Enamel steel']], $mug->raw('custom_fields'));
        self::assertSame(['title' => 'Enamel trail mug | Northern Trail', 'description' => 'Enamel trail mug from Northern Trail.'], $mug->seo());
        self::assertTrue($mug->bool('simple'), 'one variant with no option values: the base variant');
        $base = $mug->records('variants')[0];
        self::assertSame('gid://bigcommerce/Variant/1110', $base->string('gid'));
        self::assertSame('BC-MUG-1', $base->nullableString('sku'));
        self::assertSame('0778899100018', $base->nullableString('gtin'), "the product's GTIN for its base variant");
        self::assertSame('24', $base->string('regular_price'), "an unset variant price is the product's");
        self::assertNull($base->nullableString('sale_price'), 'a zero sale price is no sale');
        self::assertNull($base->nullableString('cost'), 'a zero cost is no cost');
        self::assertSame(['value' => '0.4', 'unit' => 'kg'], $base->record('weight')?->all(), 'in the store unit');
        self::assertTrue($base->bool('manage_stock'));
        self::assertSame(12, $base->nullableInt('stock_quantity'), 'product-level tracking on a simple product');
        self::assertFalse($base->bool('virtual'));

        self::assertFalse($toque->bool('simple'));
        self::assertSame([['name' => 'Colour', 'position' => 1, 'values' => ['Red', 'Navy']]], $toque->raw('attributes'));
        self::assertSame(['gid://bigcommerce/Category/22', 'gid://bigcommerce/Category/21'], $toque->strings('collections'));
        [$red, $navy] = $toque->records('variants');
        self::assertSame(['Colour' => 'Red'], $red->stringMap('options'));
        self::assertSame('Red', $red->string('title'));
        self::assertSame('30', $red->string('regular_price'));
        self::assertSame(5, $red->nullableInt('stock_quantity'));
        self::assertSame(['value' => '0.15', 'unit' => 'kg'], $red->record('weight')?->all(), "the product's weight");
        self::assertNull($red->nullableString('image'));
        self::assertSame('32.5', $navy->string('regular_price'), 'its own price, sent as a JSON number');
        self::assertSame(0, $navy->nullableInt('stock_quantity'));
        self::assertSame(self::MEDIA . '/img/toque-navy.png', $navy->nullableString('image'));
        self::assertSame('0778899100025', $navy->nullableString('gtin'));

        self::assertSame('private', $lantern->string('status'), 'a hidden product is kept, private');
        $only = $lantern->records('variants')[0];
        self::assertFalse($only->bool('manage_stock'), 'no inventory tracking');
        self::assertNull($only->nullableInt('stock_quantity'));
        self::assertNull($only->nullableString('sku'));
        self::assertNull($only->record('weight'), 'a zero weight is no weight');
        self::assertSame(['"Prototype lantern" has 1 variant(s) without a SKU; WooCommerce Square needs one on each.'], $desired[2]->warnings);
        self::assertSame('bigcommerce-1130', Values::of((new ProductMapper(true))->map($this->nodes('v1', Kind::Product)[2]))->records('variants')[0]->nullableString('sku'));
    }

    public function testPriceChangesAndVariantPriceFallbacks(): void
    {
        [$mug] = $this->mapAll('v2', Kind::Product, new ProductMapper(false));
        self::assertSame('26', $mug->records('variants')[0]->string('regular_price'));

        $product = $this->nodes('v1', Kind::Product)[1];
        $raw = $product->raw();
        $variants = is_array($raw['variants'] ?? null) ? $raw['variants'] : [];
        $onSale = [
            ...$raw,
            'sale_price' => '27.5000',
            'variants' => [[...(is_array($variants[0] ?? null) ? $variants[0] : []), 'sale_price' => 0.1, 'cost_price' => 1e2], ...array_slice($variants, 1)],
        ];
        [$red, $navy] = Values::of((new ProductMapper(false))->map(new Node($onSale, $product->id())))->records('variants');
        self::assertSame('0.1', $red->nullableString('sale_price'), 'a variant sale price is read exactly');
        self::assertSame('100', $red->nullableString('cost'), 'an exponent is expanded exactly');
        self::assertSame('27.5', $navy->nullableString('sale_price'), "an unset variant sale price is the product's");
    }

    public function testAVariableProductTrackedAsAWholeWarns(): void
    {
        $product = $this->nodes('v1', Kind::Product)[1];

        $desired = (new ProductMapper(false))->map(new Node([...$product->raw(), 'inventory_tracking' => 'product'], $product->id()));

        self::assertFalse(Values::of($desired)->records('variants')[0]->bool('manage_stock'));
        self::assertContains('"Wool toque" tracks stock for the whole product; its variations are mirrored untracked (the product\'s stock is meta).', $desired->warnings);
    }

    public function testCatalogFlags(): void
    {
        [$mug, $toque] = $this->nodes('v1', Kind::Product);
        self::assertNull(Values::of((new ProductMapper(false))->map($toque))->raw('catalog'), 'no flag: no catalog field');

        $hidden = Values::of((new ProductMapper(false))->map(new Node(
            [...$mug->raw(), 'is_price_hidden' => true, 'price_hidden_label' => ' Call for price ', 'availability' => 'disabled'],
            $mug->id(),
        )));
        self::assertSame(
            ['price_hidden' => true, 'price_label' => 'Call for price', 'purchasable' => false, 'purchase_message' => null, 'hidden' => false],
            $hidden->raw('catalog'),
            'a hidden price with its label; an unavailable product is browsable, not buyable',
        );

        $raw = $toque->raw();
        $variants = $raw['variants'];
        self::assertIsArray($variants);
        self::assertIsArray($variants[1]);
        $variants[1] = [...$variants[1], 'purchasing_disabled' => true, 'purchasing_disabled_message' => 'Back in spring'];
        $desired = (new ProductMapper(false))->map(new Node([...$raw, 'variants' => $variants], $toque->id()));
        [$red, $navy] = Values::of($desired)->records('variants');
        self::assertNull($red->raw('catalog'));
        self::assertSame(
            ['price_hidden' => false, 'price_label' => null, 'purchasable' => false, 'purchase_message' => 'Back in spring', 'hidden' => false],
            $navy->raw('catalog'),
        );
        self::assertSame([], array_filter($desired->warnings, static fn(string $w): bool => str_contains($w, "doesn't sell")), 'enforced, not warned');
    }

    public function testPreOrders(): void
    {
        [$mug] = $this->nodes('v1', Kind::Product);
        self::assertNull(Values::of((new ProductMapper(false))->map($mug))->raw('preorder'));

        $preorder = Values::of((new ProductMapper(false))->map(new Node([
            ...$mug->raw(),
            'availability' => 'preorder',
            'preorder_release_date' => '2027-03-01T00:00:00+00:00',
            'preorder_message' => 'Ships %%DATE%%',
            'is_preorder_only' => true,
        ])))->record('preorder');

        self::assertNotNull($preorder);
        self::assertSame('2027-03-01T00:00:00Z', $preorder->nullableString('release_date'));
        self::assertSame('Ships {date}', $preorder->nullableString('message'), "BigCommerce's date placeholder becomes the companion's");
        self::assertTrue($preorder->bool('ends_on_release'), 'is_preorder_only: the pre-order ends on its release date');
        self::assertSame('upfront', $preorder->string('payment'));
    }

    public function testModifiers(): void
    {
        $price = static fn(string $adjuster, float $value): array => ['adjusters' => ['price' => ['adjuster' => $adjuster, 'adjuster_value' => $value]]];
        $modifier = static fn(int $id, string $type, string $name, mixed ...$more): array => ['id' => $id, 'type' => $type, 'display_name' => $name, 'required' => false, 'sort_order' => $id, ...$more];
        $mug = $this->nodes('v1', Kind::Product)[0];
        $mapped = (new ProductMapper(false))->map(new Node([...$mug->raw(), 'modifiers' => [
            $modifier(2, 'checkbox', 'Gift wrap', config: ['checkbox_label' => 'Wrap it'], option_values: [
                ['id' => 1, 'label' => 'Yes', 'sort_order' => 0, 'value_data' => ['checked_value' => true], ...$price('relative', 5)],
                ['id' => 2, 'label' => 'No', 'sort_order' => 1, 'value_data' => ['checked_value' => false]],
            ]),
            $modifier(1, 'text', 'Engraving', required: true, config: ['text_characters_limited' => true, 'text_max_length' => 20]),
            $modifier(3, 'multi_line_text', 'Card', config: ['text_characters_limited' => false, 'text_max_length' => 99]),
            $modifier(4, 'numbers_only_text', 'Year'),
            $modifier(5, 'swatch', 'Rim', option_values: [
                ['id' => 3, 'label' => 'Brass', 'sort_order' => 1, ...$price('percentage', 10)],
                ['id' => 4, 'label' => 'Steel', 'sort_order' => 0],
                ['id' => 5, 'label' => 'Gold', 'sort_order' => 2, 'adjusters' => ['purchasing_disabled' => ['status' => true, 'message' => 'Sold out']]],
            ]),
            $modifier(6, 'product_list', 'Add a spoon', config: ['product_list_adjusts_pricing' => true], option_values: [['id' => 6, 'label' => 'Spoon', 'sort_order' => 0]]),
            $modifier(7, 'product_list', 'Free sample', config: ['product_list_adjusts_inventory' => true], option_values: [['id' => 7, 'label' => 'Tea', 'sort_order' => 0]]),
            $modifier(8, 'date', 'Deliver on'),
            $modifier(9, 'file', 'Logo'),
        ]], $mug->id()));

        self::assertSame([
            ['Engraving', 'text', true, '0', 'flat', 20, []],
            ['Gift wrap', 'checkboxes', false, '0', 'flat', null, ['Wrap it 5 flat']],
            ['Card', 'textarea', false, '0', 'flat', null, []],
            ['Year', 'text', false, '0', 'flat', null, []],
            ['Rim', 'choice', false, '0', 'flat', null, ['Steel 0 flat', 'Brass 10 percent']],
            ['Free sample', 'choice', false, '0', 'flat', null, ['Tea 0 flat']],
            ['Deliver on', 'date', false, '0', 'flat', null, []],
            ['Logo', 'file', false, '0', 'flat', null, []],
        ], self::options($mapped));
        self::assertCount(3, array_filter($mapped->warnings, static fn(string $warning): bool => preg_match('/"(Year|Add a spoon|Free sample)"/', $warning) === 1));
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
        [$ingrid, $tomas] = $this->mapAll('v1', Kind::Customer, new CustomerMapper());

        self::assertSame('ingrid@example.com', $ingrid->nullableString('email'));
        self::assertSame('bigcommerce-41', $ingrid->string('username'));
        self::assertSame('Prefers email.', $ingrid->nullableString('note'));
        self::assertSame('2026-09-01T10:00:00Z', $ingrid->nullableString('created_at'));
        self::assertSame([
            'first_name' => 'Ingrid', 'last_name' => 'Johansson', 'company' => 'Trail Co-op', 'address_1' => '12 Spruce Lane',
            'city' => 'Canmore', 'state' => 'Alberta', 'postcode' => 'T1W 2B2', 'country' => 'CA', 'phone' => '+1 403-555-0141',
        ], $ingrid->record('billing')?->all(), "the first saved address, with the customer's phone");
        self::assertSame($ingrid->raw('billing'), $ingrid->raw('shipping'));
        self::assertNull($tomas->record('billing'), 'no saved address');
        self::assertSame(1, $ingrid->record('customer')?->int('origin_channel_id'));
        self::assertNull($ingrid->record('b2b_group'), 'in no customer group');
        self::assertSame([
            'gid' => 'gid://bigcommerce/CustomerGroup/3',
            'name' => 'Trade',
            'discount' => 0.0,
            'prices' => [['product_gid' => 'gid://bigcommerce/Product/111', 'price' => 18.5]],
            'catalog' => ['collection_gids' => ['gid://bigcommerce/Category/21']],
            'tax_exempt' => false,
        ], $tomas->record('b2b_group')?->all(), 'the group: its product price and category access');
    }

    public function testACustomerGroupsPriceListPricesItsVariants(): void
    {
        $maya = $this->nodes('v2', Kind::Customer)[2];
        $desired = (new CustomerMapper())->map($maya);
        $group = Values::of($desired)->record('b2b_group');

        self::assertSame([
            ['variant_gid' => 'gid://bigcommerce/Variant/1110', 'price' => 20.0],
            ['variant_gid' => 'gid://bigcommerce/Variant/1121', 'price' => 22.5],
        ], $group?->raw('prices'), "the fallback list's price, and the sale price where there is one");
        self::assertSame([], $desired->warnings);

        $raw = $maya->raw();
        $raw['customer_group'] = ['id' => 5, 'name' => 'Dealers', 'discount_rules' => [['type' => 'price_list', 'price_list_id' => 7]], 'price_records' => [
            ['variant_id' => 1110, 'price' => 20.0, 'calculated_price' => 20.0, 'bulk_pricing_tiers' => [['quantity_min' => 10, 'quantity_max' => 0, 'type' => 'fixed', 'amount' => 18.0]]],
        ]];
        self::assertStringContainsString('for larger quantities', (new CustomerMapper())->map(new Node($raw))->warnings[0]);
    }

    public function testAReturnIsKeptOnItsOrder(): void
    {
        [$node] = $this->nodes('v1', Kind::Return);
        $return = Values::of((new ReturnMapper())->map($node));

        self::assertSame('gid://bigcommerce/Return/301', $node->id());
        self::assertSame(['RMA-301', ['gid://bigcommerce/Order/501'], []], [$return->string('name'), $return->raw('order_gids'), $return->raw('refunds')]);
        self::assertSame([
            'order_gid' => 'gid://bigcommerce/Order/501',
            'status' => 'approved',
            'items' => [['line_item_gid' => 'gid://bigcommerce/OrderProduct/5012', 'quantity' => 1]],
            'created_at' => '2026-09-06T15:00:00Z',
            'reason' => 'Wrong size',
            'note' => 'Too small.',
        ], $return->record('request')?->all());
        self::assertSame('completed', Values::of((new ReturnMapper())->map($this->nodes('v2', Kind::Return)[0]))->record('request')?->string('status'));
    }

    #[DataProvider('returnStatuses')]
    public function testHowFarAReturnGotIsReadFromItsItems(string $status, string $itemStatus, string $outcome, string $expected): void
    {
        $raw = $this->nodes('v1', Kind::Return)[0]->raw();
        $raw['status'] = $status;
        $raw['items'] = [['line_id' => 5012, 'quantity' => 1, 'status' => $itemStatus, 'reasonSnapshot' => ['name' => ['forMerchant' => 'Wrong size']], 'resolution' => ['outcome' => $outcome, 'merchantName' => '']]];

        self::assertSame($expected, Values::of((new ReturnMapper())->map(new Node($raw)))->record('request')?->string('status'));
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function returnStatuses(): iterable
    {
        yield 'asked for' => ['OPEN', 'OPEN', 'UNRESOLVED', 'requested'];
        yield 'authorized' => ['IN_PROGRESS', 'AUTHORIZED', 'UNRESOLVED', 'approved'];
        yield 'arrived' => ['IN_PROGRESS', 'RECEIVED', 'UNRESOLVED', 'received'];
        yield 'exchanged' => ['CLOSED', 'RESOLVED', 'EXCHANGE', 'completed'];
        yield 'declined' => ['CLOSED', 'RESOLVED', 'DECLINE', 'rejected'];
        yield 'cancelled' => ['CANCELLED', 'OPEN', 'UNRESOLVED', 'cancelled'];
    }

    public function testAReturnOfNothingOrWithAnUnknownStatusIsUnsupported(): void
    {
        $raw = $this->nodes('v1', Kind::Return)[0]->raw();
        foreach ([[...$raw, 'items' => []], [...$raw, 'status' => 'LOST']] as $wrong) {
            try {
                (new ReturnMapper())->map(new Node($wrong));
                self::fail('mapped');
            } catch (Unsupported $e) {
                self::assertStringContainsString('RMA-301', $e->getMessage());
            }
        }
    }

    public function testCategoriesAndProductsInTheStorefrontsOtherLanguages(): void
    {
        $categories = $this->nodes('v1', Kind::CollectionTranslation);
        self::assertCount(1, $categories, 'one with nothing translated is left out, and so is an inactive language');
        $kitchen = Values::of((new PairTranslationMapper(Kind::CollectionTranslation, new CategoryMapper()))->map($categories[0]) ?? self::fail('translated'));
        self::assertSame(['en', 'fr', 'Cuisine de camp'], [$kitchen->string('from'), $kitchen->string('language'), $kitchen->string('name')]);

        $mapper = new PairTranslationMapper(Kind::ProductTranslation, new ProductMapper(false));
        [$mug, $toque] = array_map(static fn(Node $node): Values => Values::of($mapper->map($node) ?? self::fail('translated')), $this->nodes('v1', Kind::ProductTranslation));
        self::assertSame(['Tasse de sentier émaillée', '<p>Une tasse pour le sentier.</p>'], [$mug->string('name'), $mug->string('description_html')]);
        self::assertSame(['Wool toque', ['Colour' => ['Red' => 'Rouge']]], [$toque->string('name'), $toque->raw('options')], 'only what is translated reads differently');
    }

    public function testABuyersB2bCompany(): void
    {
        $tomas = $this->nodes('v1', Kind::Customer)[1];
        self::assertNull(Values::of((new CustomerMapper())->map($tomas))->record('b2b_company'), 'buys for themselves');

        $raw = $tomas->raw();
        $raw['b2b_company'] = ['companyId' => 11, 'companyName' => 'Fjord Outfitters', 'companyPhone' => '+1 709-555-0123', 'address' => [
            'firstName' => 'Tomas', 'lastName' => 'Berg', 'addressLine1' => '9 Water St', 'addressLine2' => '', 'city' => "St. John's",
            'stateCode' => 'NL', 'zipCode' => 'A1C 1A1', 'countryCode' => 'CA', 'phoneNumber' => '',
        ]];
        self::assertSame([
            'gid' => 'gid://bigcommerce/Company/11',
            'name' => 'Fjord Outfitters',
            'tax_id' => '',
            'address' => [
                'first_name' => 'Tomas', 'last_name' => 'Berg', 'company' => 'Fjord Outfitters', 'address_1' => '9 Water St', 'city' => "St. John's",
                'state' => 'NL', 'postcode' => 'A1C 1A1', 'country' => 'CA', 'phone' => '+1 709-555-0123',
            ],
        ], Values::of((new CustomerMapper())->map(new Node($raw)))->record('b2b_company')?->all(), "the company's phone when the address has none");

        unset($raw['b2b_company']['address']);
        self::assertSame([], Values::of((new CustomerMapper())->map(new Node($raw)))->record('b2b_company')?->raw('address'));
    }

    public function testStockAtOtherLocationsIsShownAndNotSold(): void
    {
        $toque = $this->nodes('v1', Kind::Product)[1];
        $red = Values::of((new ProductMapper(false))->map($toque))->records('variants')[0];

        self::assertSame(5, $red->nullableInt('stock_quantity'));
        self::assertSame([
            ['key' => 'bigcommerce-1', 'name' => 'Default location', 'quantity' => 5, 'sellable' => true],
            ['key' => 'bigcommerce-2', 'name' => 'Canmore shop', 'quantity' => 4, 'sellable' => false],
        ], $red->raw('location_stock'));

        $raw = $toque->raw();
        $raw['variants'] = array_map(static function (Node $variant): array {
            $locations = $variant->raw()['locations'];
            self::assertIsArray($locations);
            self::assertIsArray($locations[1]);
            $locations[1]['location_enabled'] = false;

            return [...$variant->raw(), 'locations' => $locations];
        }, $toque->list('variants'));
        self::assertNull(Values::of((new ProductMapper(false))->map(new Node($raw)))->records('variants')[0]->raw('location_stock'), 'only the default location is left');
    }

    public function testCustomerGroupRulesWithNoB2bEquivalentAreWarnedOf(): void
    {
        $tomas = (new CustomerMapper())->map($this->nodes('v1', Kind::Customer)[1]);

        self::assertCount(1, $tomas->warnings);
        self::assertStringContainsString('product rule (fixed)', $tomas->warnings[0]);
    }

    public function testACustomerGroupsStoreWideDiscountIsItsPriceListDiscount(): void
    {
        $raw = $this->nodes('v1', Kind::Customer)[1]->raw();
        $raw['customer_group'] = ['id' => 4, 'name' => 'Wholesale', 'category_access' => ['type' => 'all'], 'discount_rules' => [['type' => 'all', 'method' => 'percent', 'amount' => '10.0000']]];
        $group = Values::of((new CustomerMapper())->map(new Node($raw)))->record('b2b_group');

        self::assertNotNull($group);
        self::assertSame(10.0, $group->raw('discount'));
        self::assertSame([], $group->records('prices'));
        self::assertNull($group->record('catalog'), 'every category');
    }

    public function testCoupons(): void
    {
        $nodes = $this->nodes('v1', Kind::Discount);
        $mapper = new DiscountMapper();
        $welcome = Values::of($mapper->map($nodes[0]) ?? self::fail('the welcome coupon maps'));
        $shipping = Values::of($mapper->map($nodes[1]) ?? self::fail('the free-shipping coupon maps'));

        self::assertSame('Welcome', $welcome->string('title'));
        self::assertSame(['BC-WELCOME'], $welcome->strings('codes'));
        self::assertSame('fixed_cart', $welcome->string('discount_type'), 'an amount off the order');
        self::assertSame('4.5', $welcome->string('amount'));
        self::assertSame('50', $welcome->nullableString('minimum_subtotal'));
        self::assertSame(100, $welcome->nullableInt('usage_limit'));
        self::assertTrue($welcome->bool('once_per_customer'));
        self::assertSame('2026-09-01T10:00:00Z', $welcome->string('starts_at'));
        self::assertSame('2026-12-31T23:59:00Z', $welcome->nullableString('expires_at'), 'an RFC 2822 expiry');
        self::assertSame([], $welcome->strings('collection_gids'), 'category 0 is the whole store');
        self::assertTrue($shipping->bool('free_shipping'));
        self::assertSame('0', $shipping->string('amount'));
        self::assertNull($shipping->nullableInt('usage_limit'), '0 uses is unlimited');
        self::assertNull($mapper->map($nodes[2]), 'a disabled coupon maps to nothing, so its code is retired');
        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage('shipping_discount');
        $mapper->map($nodes[3]);
    }

    public function testCouponsLimitedToProductsOrCategories(): void
    {
        $coupon = $this->nodes('v1', Kind::Discount)[2];
        $percent = new Node([...$coupon->raw(), 'enabled' => true], $coupon->id());
        $byCategory = new Node([...$coupon->raw(), 'enabled' => true, 'type' => 'per_item_discount', 'applies_to' => ['entity' => 'categories', 'ids' => [22]]], $coupon->id());
        $orderWide = new Node([...$coupon->raw(), 'enabled' => true, 'type' => 'per_total_discount'], $coupon->id());

        $toques = Values::of((new DiscountMapper())->map($percent) ?? self::fail('maps'));
        self::assertSame('percent', $toques->string('discount_type'));
        self::assertSame('20', $toques->string('amount'));
        self::assertSame(['gid://bigcommerce/Product/112'], $toques->strings('product_gids'));
        $headwear = Values::of((new DiscountMapper())->map($byCategory) ?? self::fail('maps'));
        self::assertSame('fixed_product', $headwear->string('discount_type'), 'an amount off each item');
        self::assertSame(['gid://bigcommerce/Category/22'], $headwear->strings('collection_gids'));
        $this->expectException(Unsupported::class);
        (new DiscountMapper())->map($orderWide);
    }

    public function testCouponPromotions(): void
    {
        $nodes = $this->nodes('v1', Kind::Discount);
        $fall = Values::of((new DiscountMapper())->map($nodes[4]) ?? self::fail('the coupon promotion maps'));

        self::assertSame('Fall 15% off', $fall->string('title'));
        self::assertSame(['BC-FALL15'], $fall->strings('codes'));
        self::assertSame('percent', $fall->string('discount_type'));
        self::assertSame('15', $fall->string('amount'));
        self::assertSame('40', $fall->nullableString('minimum_subtotal'), 'the minimum-spend condition');
        self::assertTrue($fall->bool('once_per_customer'));
        self::assertSame('2026-09-01T00:00:00Z', $fall->string('starts_at'));
        self::assertSame('2026-12-31T23:59:59Z', $fall->nullableString('expires_at'));
        self::assertSame([], $fall->records('rules'), 'a coupon applies it, so no discount rule');
    }

    public function testAnAutomaticPromotionIsADiscountRule(): void
    {
        $five = Values::of((new DiscountMapper())->map($this->nodes('v1', Kind::Discount)[5]) ?? self::fail('maps'));

        self::assertSame([], $five->strings('codes'), 'no coupon');
        self::assertSame([DiscountRuleContract::rule(
            'Five dollars off everything',
            DiscountRuleContract::ORDER,
            DiscountRuleContract::AMOUNT_OFF,
            5.0,
            startsAt: '2026-09-01T00:00:00Z',
            endsAt: '2026-12-31T23:59:59Z'
        )], array_map(static fn(Values $rule): array => $rule->all(), $five->records('rules')));
    }

    public function testCouponPromotionsACouponCannotApplyAreDiscountRulesRedeemedByTheirCode(): void
    {
        $promotion = $this->nodes('v1', Kind::Discount)[4];
        $raw = $promotion->raw();
        $rule = $promotion->list('rules')[0]->raw();
        $rules = static fn(array $change): array => array_map(
            static fn(Values $r): array => $r->all(),
            Values::of((new DiscountMapper())->map(new Node([...$raw, ...$change], $promotion->id())) ?? self::fail('maps'))->records('rules')
        );

        $items = $rules(['rules' => [['action' => ['cart_items' => ['discount' => ['fixed_amount' => '3'], 'items' => ['categories' => [21]]]]]]]);
        self::assertSame(
            ['product', 'amount_off', 3.0, 'BC-FALL15', ['gid://bigcommerce/Category/21'], 1],
            [$items[0]['effect'], $items[0]['adjustment'], $items[0]['value'], $items[0]['code'], $items[0]['collection_gids'], $items[0]['customer_limit']]
        );
        $total = $rules(['rules' => [['action' => ['cart_items' => ['discount' => ['fixed_amount' => '3'], 'as_total' => true]]]]]);
        self::assertSame('order', $total[0]['effect'], 'an amount spread across the items is an order discount on them');
        $capped = $rules(['rules' => [['action' => ['cart_value' => ['discount' => ['percentage_amount' => '10'], 'maximum_allowed_discount_amount' => '20']]]]]);
        self::assertSame(['order', 'percent', 10.0, 20.0], [$capped[0]['effect'], $capped[0]['adjustment'], $capped[0]['value'], $capped[0]['cap']]);
        $two = $rules(['rules' => [$rule, ['action' => ['shipping' => ['free_shipping' => true]]]]]);
        self::assertSame(['Fall 15% off (1)', 40.0, 'Fall 15% off (2)', 'shipping', 100.0], [$two[0]['name'], $two[0]['min_order'], $two[1]['name'], $two[1]['effect'], $two[1]['value']]);
    }

    public function testACodePromotionForEveryoneTakesMoneyOffTheNamedProducts(): void
    {
        $promotion = $this->nodes('v1', Kind::Discount)[4];
        $forEveryone = new Node([
            ...$promotion->raw(),
            'customer' => null,
            'rules' => [['action' => ['cart_items' => ['discount' => ['fixed_amount' => '3'], 'items' => ['products' => [111]]]]]],
        ], $promotion->id());

        $rule = Values::of((new DiscountMapper())->map($forEveryone) ?? self::fail('maps'))->records('rules')[0];

        self::assertSame(['gid://bigcommerce/Product/111'], $rule->strings('product_gids'));
        self::assertSame(3.0, $rule->amount('value'));
    }

    /** @return iterable<string, array{int, array<string, mixed>, string}> */
    public static function limitsACouponCannotKeep(): iterable
    {
        $code = static fn(string $text): array => ['code' => $text, 'max_uses' => 0, 'max_uses_per_customer' => 1];
        yield 'a coupon for some countries' => [0, ['restricted_to' => ['countries' => ['CA']]], 'limited to some countries or shipping methods'];
        yield 'a coupon for some shipping methods' => [0, ['shipping_methods' => ['fixed']], 'limited to some countries or shipping methods'];
        yield 'a coupon each customer has twice' => [0, ['max_uses_per_customer' => 2], 'can be used 2 times per customer'];
        yield 'a promotion at some hours' => [4, ['schedule' => ['week_frequency' => 1]], 'has a schedule condition'];
        yield 'a code with a limit of its own' => [4, ['codes' => [[...$code('ONE'), 'max_uses' => 5]]], 'a code with its own schedule or use limits'];
        yield 'one limit for two codes' => [4, ['max_uses' => 10, 'codes' => [$code('ONE'), $code('TWO')]], 'limits uses across 10 codes'];
        yield 'two codes for a discount rule' => [
            4,
            ['codes' => [$code('ONE'), $code('TWO')], 'rules' => [['action' => ['shipping' => ['free_shipping' => true]]]]],
            'a rule is redeemed by one code; it has 2',
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('limitsACouponCannotKeep')]
    public function testALimitACouponCannotKeepIsRefusedWithItsReason(int $index, array $change, string $reason): void
    {
        $discount = $this->nodes('v1', Kind::Discount)[$index];

        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage($reason);
        (new DiscountMapper())->map(new Node([...$discount->raw(), ...$change], $discount->id()));
    }

    public function testPromotionsWooCommerceCannotApplyAreUnsupported(): void
    {
        $promotion = $this->nodes('v1', Kind::Discount)[4];
        $raw = $promotion->raw();
        $variants = [
            'customer group' => ['customer' => ['group_ids' => [2], 'minimum_order_count' => 0, 'excluded_group_ids' => []]],
            'item condition' => ['rules' => [['action' => ['cart_value' => ['discount' => ['fixed_amount' => '5']]], 'condition' => ['cart' => ['items' => ['brands' => [5]]]]]]],
            'items by brand' => ['rules' => [['action' => ['cart_items' => ['discount' => ['percentage_amount' => '10'], 'items' => ['brands' => [5]]]]]]],
            'cheapest item only' => ['rules' => [['action' => ['cart_items' => ['discount' => ['percentage_amount' => '10'], 'strategy' => 'LEAST_EXPENSIVE_ONLY']]]]],
            'gift' => ['rules' => [['action' => ['gift_item' => ['product_id' => 111, 'quantity' => 1]]]]],
            'shipping in some zones' => ['rules' => [['action' => ['shipping' => ['free_shipping' => true, 'zone_ids' => [2]]]]]],
        ];
        $unsupported = [];
        foreach ($variants as $case => $change) {
            try {
                (new DiscountMapper())->map(new Node([...$raw, ...$change], $promotion->id()));
            } catch (Unsupported) {
                $unsupported[] = $case;
            }
        }
        self::assertSame(array_keys($variants), $unsupported);
        self::assertNull((new DiscountMapper())->map(new Node([...$raw, 'status' => 'DISABLED'], $promotion->id())), 'a disabled promotion maps to nothing');
    }

    public function testOrders(): void
    {
        [$shipped, $pending] = $this->mapAll('v1', Kind::Order, new OrderMapper());
        $products = $this->mapAll('v1', Kind::Product, new ProductMapper(false));

        self::assertSame('#501', $shipped->string('name'));
        self::assertSame('2026-09-01T16:00:00Z', $shipped->string('created_at'), 'RFC 2822 → ISO 8601 UTC');
        self::assertSame('CAD', $shipped->string('currency'));
        self::assertFalse($shipped->bool('prices_include_tax'));
        self::assertSame('gid://bigcommerce/Customer/41', $shipped->nullableString('customer_gid'));
        self::assertSame('ingrid@example.com', $shipped->nullableString('email'));
        self::assertSame('completed', $shipped->string('status'), 'Shipped');
        self::assertSame([
            'first_name' => 'Ingrid', 'last_name' => 'Johansson', 'address_1' => '12 Spruce Lane', 'city' => 'Canmore',
            'state' => 'Alberta', 'postcode' => 'T1W 2B2', 'country' => 'CA', 'phone' => '+1 403-555-0141',
        ], $shipped->record('billing')?->all());
        self::assertSame('T1W 2B2', $shipped->record('shipping')?->nullableString('postcode'));
        self::assertSame(['BC-WELCOME'], $shipped->strings('coupons'));
        [$mugLine, $toqueLine] = $shipped->records('line_items');
        self::assertSame('gid://bigcommerce/OrderProduct/5011', $mugLine->string('gid'));
        self::assertSame('gid://bigcommerce/Product/111', $mugLine->nullableString('product_gid'));
        self::assertSame($products[0]->records('variants')[0]->string('gid'), $mugLine->nullableString('variant_gid'), "a simple product's line points at its base variant");
        self::assertSame($products[1]->records('variants')[1]->string('gid'), $toqueLine->nullableString('variant_gid'), 'a line points at the variant the product mapped');
        self::assertSame('48', $mugLine->string('subtotal'), '2 × 24, before the coupon');
        self::assertSame('44', $mugLine->string('total'), 'after its share of the coupon');
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'amount' => '2.2']], $mugLine->raw('taxes'));
        self::assertSame('BC-MUG-1', $mugLine->nullableString('sku'));
        self::assertSame(2, $mugLine->int('quantity'));
        self::assertSame(['Colour' => 'Navy'], $toqueLine->stringMap('attributes'));
        self::assertSame('32', $toqueLine->string('total'));
        self::assertSame(
            [['title' => 'Canada Post Expedited', 'code' => null, 'source' => 'bigcommerce', 'total' => '12', 'taxes' => [['title' => 'GST', 'rate' => '0.05', 'amount' => '0.6']]]],
            $shipped->raw('shipping_lines'),
        );
        self::assertSame([['title' => 'GST', 'rate' => '0.05', 'order_amount' => null]], $shipped->raw('tax_lines'));
        self::assertSame('4.5', $shipped->string('discount_total'));
        self::assertSame('12', $shipped->string('shipping_total'));
        self::assertSame('4.4', $shipped->string('tax_total'));
        self::assertSame('92.4', $shipped->string('total'));
        self::assertSame([], $shipped->raw('fees'));
        self::assertSame('2026-09-01T16:00:00Z', $shipped->nullableString('processed_at'), 'captured');
        self::assertSame('2026-09-03T11:00:00Z', $shipped->nullableString('closed_at'));
        self::assertSame('Please leave it at the back door.', $shipped->nullableString('customer_note'));
        self::assertSame('Credit Card', $shipped->nullableString('payment_method_title'));
        self::assertSame([
            [
                'gid' => 'gid://bigcommerce/Shipment/1',
                'created_at' => '2026-09-03T11:00:00Z',
                'author' => null,
                'message' => 'BigCommerce shipment: Canada Post CP123456789CA https://www.canadapost-postescanada.ca/track/CP123456789CA',
            ],
            ['gid' => 'gid://bigcommerce/StaffNote/501', 'created_at' => '2026-09-01T16:00:00Z', 'author' => 'Staff', 'message' => 'Gift for her brother.'],
        ], $shipped->raw('notes'));
        self::assertSame([['CP123456789CA', 'Canada Post']], array_map(static fn(Values $parcel): array => [$parcel->string('number'), $parcel->nullableString('carrier')], $shipped->records('tracking')), 'what the customer follows the parcel with');
        self::assertSame('captured', $shipped->record('order')?->nullableString('payment_status'));

        self::assertSame('pending', $pending->string('status'));
        self::assertNull($pending->nullableString('customer_gid'), 'a guest order');
        self::assertNull($pending->nullableString('processed_at'), 'not paid');
        self::assertSame('Pickup in store', $pending->records('shipping_lines')[0]->string('title'));
        self::assertSame('31.5', $pending->string('total'));
    }

    public function testRefundsAndNewOrders(): void
    {
        [$refunded, , $new] = $this->mapAll('v2', Kind::Order, new OrderMapper());

        self::assertSame('completed', $refunded->string('status'), 'partially refunded after shipping');
        self::assertSame([[
            'gid' => 'gid://bigcommerce/Refund/9001',
            'created_at' => '2026-09-10T15:00:00Z',
            'note' => 'Mug arrived dented',
            'amount' => '10',
            'lines' => [],
        ]], $refunded->raw('refunds'));
        self::assertSame('processing', $new->string('status'), 'Awaiting Fulfillment');
        self::assertSame('gid://bigcommerce/Customer/43', $new->nullableString('customer_gid'));
        self::assertSame('35.7', $new->string('total'));
    }

    public function testARefundNamesTheProductsThatCameBack(): void
    {
        $order = $this->nodes('v2', Kind::Order)[0];
        $refund = ['id' => 9002, 'created' => '2026-09-11T15:00:00Z', 'reason' => 'Too small', 'total_amount' => '50.0000', 'items' => [
            ['item_type' => 'PRODUCT', 'item_id' => 5012, 'quantity' => 1, 'requested_amount' => '32.0000'],
            ['item_type' => 'PRODUCT', 'item_id' => 5011, 'quantity' => 0, 'requested_amount' => '6.0000'],
            ['item_type' => 'SHIPPING', 'item_id' => 1, 'quantity' => 1, 'requested_amount' => '12.0000'],
        ]];

        $mapped = Values::of((new OrderMapper())->map(new Node([...$order->raw(), 'refunds' => [$refund]], $order->id())) ?? self::fail('maps'));

        $refunded = $mapped->records('refunds')[0];
        self::assertSame('50', $refunded->string('amount'), 'all that was paid back');
        self::assertSame(
            [['line_item_gid' => 'gid://bigcommerce/OrderProduct/5012', 'quantity' => 1, 'subtotal' => '32']],
            $refunded->raw('lines'),
            'shipping, and money back without the product, put nothing back in stock',
        );
    }

    public function testWhatACustomerWroteForALineIsKeptAndAnOrderWithoutFeesHasNone(): void
    {
        $order = $this->nodes('v1', Kind::Order)[0];
        $raw = $order->raw();
        $products = is_array($raw['products'] ?? null) ? $raw['products'] : [];
        $written = [
            ...(is_array($products[1] ?? null) ? $products[1] : []),
            'configurable_fields' => [['name' => 'Name tag', 'value' => 'Robin'], ['name' => 'Left empty', 'value' => '']],
        ];

        $mapped = Values::of((new OrderMapper())->map(new Node([...$raw, 'products' => [$written], 'fees' => null], $order->id())) ?? self::fail('maps'));

        self::assertSame(['Colour' => 'Navy', 'Name tag' => 'Robin'], $mapped->records('line_items')[0]->stringMap('attributes'));
        self::assertSame([], $mapped->raw('fees'));
    }

    public function testOrderStatusRules(): void
    {
        self::assertSame('pending', OrderMapper::status(1, false));
        self::assertSame('completed', OrderMapper::status(2, true));
        self::assertSame('processing', OrderMapper::status(3, true));
        self::assertSame('refunded', OrderMapper::status(4, true));
        self::assertSame('cancelled', OrderMapper::status(5, false));
        self::assertSame('failed', OrderMapper::status(6, false));
        self::assertSame('on-hold', OrderMapper::status(7, false));
        self::assertSame('processing', OrderMapper::status(11, false));
        self::assertSame('processing', OrderMapper::status(14, false), 'partially refunded before shipping');
        self::assertSame('completed', OrderMapper::status(14, true));
        self::assertSame('pending', OrderMapper::status(99, false), 'an unknown status');
    }

    public function testIncompleteAndArchivedOrdersAreNotMirrored(): void
    {
        $order = $this->nodes('v1', Kind::Order)[1];

        self::assertNull((new OrderMapper())->map(new Node([...$order->raw(), 'status_id' => 0], $order->id())), 'an abandoned checkout');
        self::assertNull((new OrderMapper())->map(new Node([...$order->raw(), 'is_deleted' => true], $order->id())), 'an archived order');
    }

    public function testStoreCreditAndGiftCertificatesPayForAnOrderAndDoNotShrinkIt(): void
    {
        $order = $this->nodes('v1', Kind::Order)[1];
        $paid = [...$order->raw(), 'total_inc_tax' => '6.5000', 'store_credit_amount' => '20.0000', 'gift_certificate_amount' => '5.0000'];

        $total = static fn(Node $node): string => Values::of((new OrderMapper())->map($node) ?? self::fail('maps'))->string('total');

        self::assertSame('31.5', $total(new Node($paid, $order->id())), 'what was left to pay and what paid the rest');
        self::assertSame('31.5', $total(new Node([...$paid, 'gross_total' => ['inc_tax' => '31.5000', 'ex_tax' => '30.0000'], 'store_credit_amount' => '0.0000'], $order->id())), "BigCommerce's own total comes first");
    }

    public function testAnOrderWithHandlingWrappingFeesAndOnlyAnOrderTaxTotal(): void
    {
        $order = $this->nodes('v1', Kind::Order)[1];
        $raw = $order->raw();
        $addresses = is_array($raw['shipping_addresses'] ?? null) ? $raw['shipping_addresses'] : [];
        $changed = new Node([
            ...$raw,
            'taxes' => [],
            'wrapping_cost_ex_tax' => '3.0000',
            'shipping_addresses' => [[...(is_array($addresses[0] ?? null) ? $addresses[0] : []), 'handling_cost_ex_tax' => '2.0000']],
            'fees' => [['id' => 1, 'type' => 'custom_fee', 'display_name_customer' => 'Bag fee', 'display_name_merchant' => 'Bag', 'source' => 'API', 'base_cost' => 0.25, 'cost_ex_tax' => 0.25, 'cost_inc_tax' => 0.25, 'cost_tax' => 0, 'tax_class_id' => null]],
        ], $order->id());

        $mapped = Values::of((new OrderMapper())->map($changed) ?? self::fail('maps'));

        self::assertSame([
            ['name' => 'Handling', 'total' => '2', 'taxes' => []],
            ['name' => 'Gift wrapping', 'total' => '3', 'taxes' => []],
            ['name' => 'Bag fee', 'total' => '0.25', 'taxes' => []],
        ], $mapped->raw('fees'));
        self::assertSame([['title' => 'Tax', 'rate' => null, 'order_amount' => '1.5']], $mapped->raw('tax_lines'), 'a tax reported only as the order total');
    }

    public function testPages(): void
    {
        $nodes = $this->nodes('v1', Kind::Page);
        $mapper = new PageMapper();
        $about = $mapper->map($nodes[0]);
        $sizes = Values::of($mapper->map($nodes[1]));

        self::assertSame('About us', Values::of($about)->string('title'));
        self::assertSame('about-us', Values::of($about)->string('slug'));
        self::assertSame('<p>Outfitting Canadian trails since 2019.</p>', Values::of($about)->string('content_html'));
        self::assertSame('publish', Values::of($about)->string('status'));
        self::assertNull(Values::of($about)->nullableString('published_at'), 'BigCommerce keeps no publication time');
        self::assertSame(['/about-us'], $about->legacyPaths);
        self::assertSame('draft', $sizes->string('status'), 'a hidden page');
        self::assertSame('raw', $sizes->record('page')?->string('type'));
        self::assertSame('private', Values::of($mapper->map(new Node([...$nodes[0]->raw(), 'is_customers_only' => true], $nodes[0]->id())))->string('status'));
        self::assertSame(
            ['title' => 'About', 'description' => 'Who we are'],
            Values::of($mapper->map(new Node([...$nodes[0]->raw(), 'meta_title' => 'About', 'meta_description' => 'Who we are'], $nodes[0]->id())))->seo(),
        );
        $this->expectException(Unsupported::class);
        $this->expectExceptionMessage('contact_form');
        $mapper->map($nodes[2]);
    }

    public function testTheBlogAndItsPosts(): void
    {
        $blog = (new BlogMapper())->map($this->reader('v1')->page(Kind::Blog, null, null, '')->nodes[0]);
        [$post] = $this->desired('v1', Kind::Article, new ArticleMapper());
        $article = Values::of($post);

        self::assertSame('gid://bigcommerce/Blog/bcfix123', $blog->gid);
        self::assertSame('Trail Journal', Values::of($blog)->string('name'));
        self::assertSame('blog', Values::of($blog)->string('slug'));
        self::assertSame(['/blog'], $blog->legacyPaths);
        self::assertSame('Packing for a winter hike', $article->string('title'));
        self::assertSame('packing-for-a-winter-hike', $article->string('slug'));
        self::assertSame($blog->gid, $article->string('blog_gid'));
        self::assertSame('publish', $article->string('status'));
        self::assertSame('2026-09-03T09:00:00Z', $article->string('published_at'));
        self::assertSame('Ingrid Johansson', $article->nullableString('author'));
        self::assertSame(['winter', 'hiking'], $article->strings('tags'));
        self::assertSame('<p>Packing for a winter hike.</p>', $article->nullableString('excerpt_html'));
        self::assertSame(['url' => self::MEDIA . '/product_images/uploaded_images/winter-hike.png', 'alt' => 'Packing for a winter hike'], $article->record('image')?->all());
        self::assertSame(['/blog/packing-for-a-winter-hike'], $post->legacyPaths);
        $default = (new BlogMapper())->map(new Node(['id' => 'gid://bigcommerce/Blog/x', 'page' => null]));
        self::assertSame(['Blog', 'blog'], [Values::of($default)->string('name'), Values::of($default)->string('slug')], 'a store without a blog page');
    }

    public function testRedirects(): void
    {
        [$product, $external, $category] = $this->desired('v1', Kind::UrlRedirect, new UrlRedirectMapper());

        self::assertSame(['/old-trail-mug'], $product->legacyPaths);
        self::assertSame('/enamel-trail-mug', $product->redirectTarget, "to the product's own old path, which redirects to the mirrored product");
        self::assertSame('https://northerntrail.example/sale', $external->redirectTarget);
        self::assertSame('/camp-kitchen', $category->redirectTarget);
    }

    public function testAWishlistNamesItsCustomerAndProducts(): void
    {
        $nodes = $this->reader('v1')->page(Kind::Wishlist, null, null, '')->nodes;
        $birthday = (new WishlistMapper())->map($nodes[1]) ?? self::fail('a customer has it');

        self::assertSame([
            'customer_gid' => 'gid://bigcommerce/Customer/41',
            'name' => 'Birthday',
            'public' => false,
            'items' => [
                ['product_gid' => 'gid://bigcommerce/Product/112', 'variant_gid' => 'gid://bigcommerce/Variant/1122'],
                ['product_gid' => 'gid://bigcommerce/Product/113', 'variant_gid' => null],
            ],
        ], $birthday->fields);
        self::assertNull((new WishlistMapper())->map($nodes[2]), 'a list nobody owns');
    }

    public function testReviews(): void
    {
        [$approved, $pending] = $this->mapAll('v1', Kind::Review, new ReviewMapper());

        self::assertSame('gid://bigcommerce/Product/111', $approved->nullableString('product_gid'));
        self::assertSame(5, $approved->int('rating'));
        self::assertSame("<strong>Great mug</strong>\n\nKeeps coffee hot on cold mornings.", $approved->string('content'));
        self::assertSame('Ingrid J.', $approved->string('author'));
        self::assertSame('ingrid@example.com', $approved->string('email'));
        self::assertSame('2026-09-02T12:00:00Z', $approved->string('created_at'));
        self::assertTrue($approved->bool('approved'));
        self::assertFalse($approved->bool('verified'));
        self::assertFalse($pending->bool('approved'), 'a pending review is kept unapproved');
        self::assertSame('gid://bigcommerce/Product/112', $pending->nullableString('product_gid'));
        self::assertCount(3, $this->mapAll('v2', Kind::Review, new ReviewMapper()), 'a new review');
    }

    public function testMoneyAndTimesAreExact(): void
    {
        $node = new Node(['a' => 19.99, 'b' => 0.1, 'c' => 1e2, 'd' => '225.0000', 'e' => '0.0000', 'when' => 'Tue, 01 Sep 2026 10:00:00 -0600']);

        self::assertSame('19.99', Fields::decimalOrZero($node, 'a'));
        self::assertSame('0.1', Fields::decimalOrZero($node, 'b'));
        self::assertSame('100', Fields::decimalOrZero($node, 'c'));
        self::assertSame('225', Fields::decimalOrZero($node, 'd'));
        self::assertSame('0', Fields::decimalOrZero($node, 'missing'));
        self::assertNull(Fields::setAmount($node, 'e'), 'zero is unset');
        self::assertSame('2026-09-01T16:00:00Z', Fields::time($node, 'when'), 'an RFC 2822 time with an offset');
        self::assertSame('trail-mug', Fields::slug('https://northerntrail.example/kitchen/trail-mug/', 'Ignored'));
        self::assertSame('a-title', Fields::slug('/', 'A title'));
    }

    /** @return list<Values> */
    private function mapAll(string $state, Kind $kind, Mapper $mapper, ?int $limit = null): array
    {
        return array_map(Values::of(...), $this->desired($state, $kind, $mapper, $limit));
    }

    /** @return list<Desired> */
    private function desired(string $state, Kind $kind, Mapper $mapper, ?int $limit = null): array
    {
        return array_map(
            static fn(Node $node): Desired => $mapper->map($node) ?? self::fail('mapped to nothing'),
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

    private function reader(string $state): BigCommerceReader
    {
        return BigCommerceReader::connect('https://api.bigcommerce.test', 'bcfix123', 'fixture-access-token', new ScriptedTransport(new FixtureResponder('bigcommerce', $state)), new RecordingSleeper());
    }
}
