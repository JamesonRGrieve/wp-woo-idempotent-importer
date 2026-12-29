<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Identity;
use IdempotentImporter\Source\Magento\MagentoReader;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\LargeMagento;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The generated store the memory measurement imports: it must read like a real one, page by page. */
final class LargeMagentoTest extends TestCase
{
    private const PRODUCTS = 150;
    private const CUSTOMERS = 101;
    private const ORDERS = 230;

    public function testEveryCopyIsReadOnceBehindTheRecordedStore(): void
    {
        foreach ([[Kind::Product, 5 + self::PRODUCTS], [Kind::Customer, 2 + self::CUSTOMERS], [Kind::Order, 2 + self::ORDERS]] as [$kind, $expected]) {
            $gids = array_map(static fn(Node $node): string => $node->id(), self::all($kind));

            self::assertCount($expected, $gids, $kind->value);
            self::assertCount($expected, array_unique($gids), $kind->value);
        }
    }

    public function testCopiesShareNoSkuPictureOrEmailAndHaveChildrenAndStockOfTheirOwn(): void
    {
        $products = self::all(Kind::Product);
        $children = array_merge(...array_map(static fn(Node $product): array => $product->list('children'), $products));
        $skus = array_map(static fn(Node $sold): string => $sold->string('sku'), [...$products, ...$children]);
        $pictures = array_merge(...array_map(static fn(Node $product): array => array_map(static fn(Node $entry): string => $entry->string('file'), $product->list('media_gallery_entries')), $products));
        $emails = array_map(static fn(Node $customer): string => $customer->string('email'), self::all(Kind::Customer));

        self::assertCount(2 * (1 + intdiv(self::PRODUCTS, 5)), $children, 'one product in five has two');
        foreach ([$skus, $pictures, $emails] as $values) {
            self::assertGreaterThan(90, count($values));
            self::assertSame($values, array_unique($values));
        }
        foreach ($products as $product) {
            $own = array_map(static fn(Node $sold): string => $sold->string('sku'), [$product, ...$product->list('children')]);
            $stocked = array_map(static fn(Node $item): string => $item->string('sku'), $product->list('source_items'));
            self::assertSame([], array_diff($own, $stocked), $product->id());
        }
    }

    public function testOrdersAreForCopiedCustomersAndProducts(): void
    {
        $sold = [];
        foreach (self::all(Kind::Product) as $product) {
            $sold[(int) Identity::sourceId($product->id())] = true;
            foreach ($product->list('children') as $child) {
                $sold[$child->int('id')] = true;
            }
        }
        $emails = array_map(static fn(Node $customer): string => $customer->string('email'), self::all(Kind::Customer));
        $lines = [];

        foreach (array_slice(self::all(Kind::Order), 2) as $index => $order) {
            self::assertContains($order->string('customer_email'), $emails);
            self::assertCount($index % 2 === 0 ? 1 : 0, $order->list('shipments'));
            $own = [];
            foreach ($order->list('items') as $line) {
                self::assertGreaterThanOrEqual(LargeMagento::FIRST_ID, $line->int('product_id'));
                self::assertArrayHasKey($line->int('product_id'), $sold);
                $own[] = $line->int('item_id');
            }
            foreach ($order->list('shipments') as $shipment) {
                foreach ($shipment->list('items') as $item) {
                    self::assertContains($item->int('order_item_id'), $own);
                }
            }
            $lines = [...$lines, ...$own];
        }
        self::assertSame($lines, array_unique($lines));
    }

    public function testEveryProductIsReadForThePricesOfCustomerGroups(): void
    {
        $transport = new ScriptedTransport(self::store());
        self::read($transport, Kind::Customer);
        $priced = array_filter($transport->requests, static fn(array $request): bool => str_contains($request['url'], 'tier_prices'));

        self::assertCount((int) ceil((7 + self::PRODUCTS + 2 * intdiv(self::PRODUCTS, 5)) / MagentoReader::PAGE_SIZE), $priced);
    }

    public function testTheRestOfTheStoreIsTheRecordedOne(): void
    {
        $url = 'https://magento.test/rest/default/V1/store/websites';

        self::assertSame((new FixtureResponder('magento', 'v1'))->respond('GET', $url, '')->body, LargeMagento::described("5 1 0\n")->respond('GET', $url, '')->body);
    }

    public function testRefusesASizeItCannotMake(): void
    {
        $this->expectException(RuntimeException::class);

        LargeMagento::described('4 1 1');
    }

    private static function store(): LargeMagento
    {
        return LargeMagento::described(implode(' ', [self::PRODUCTS, self::CUSTOMERS, self::ORDERS]));
    }

    /** @return list<Node> */
    private static function all(Kind $kind): array
    {
        return self::read(new ScriptedTransport(self::store()), $kind);
    }

    /** @return list<Node> */
    private static function read(ScriptedTransport $transport, Kind $kind): array
    {
        $reader = MagentoReader::connect('https://magento.test', 'default', 'token', $transport, new RecordingSleeper());
        $nodes = [];
        $cursor = null;
        do {
            $page = $reader->page($kind, $cursor, null, '');
            $nodes = [...$nodes, ...$page->nodes];
            $cursor = $page->endCursor;
        } while ($page->hasNextPage);

        return $nodes;
    }
}
