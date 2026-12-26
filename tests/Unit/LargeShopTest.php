<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Ecwid\EcwidReader;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\LargeShop;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The generated store the memory measurement imports: it must read like a real one, page by page. */
final class LargeShopTest extends TestCase
{
    private const PRODUCTS = 150;
    private const CUSTOMERS = 101;
    private const ORDERS = 230;

    public function testEveryCopyIsReadOnceBehindTheRecordedStore(): void
    {
        foreach ([[Kind::Product, 3 + self::PRODUCTS], [Kind::Customer, 2 + self::CUSTOMERS], [Kind::Order, 2 + self::ORDERS]] as [$kind, $expected]) {
            $gids = array_map(static fn(Node $node): string => $node->id(), self::all($kind));

            self::assertCount($expected, $gids, $kind->value);
            self::assertCount($expected, array_unique($gids), $kind->value);
        }
    }

    public function testCopiesShareNoSkuPictureOrEmail(): void
    {
        $products = self::all(Kind::Product);
        $skus = array_filter(array_map(static fn(Node $product): ?string => $product->optionalString('sku'), $products));
        $variations = array_merge(...array_map(static fn(Node $product): array => $product->list('combinations'), $products));
        $skus = [...$skus, ...array_map(static fn(Node $variation): string => $variation->string('sku'), $variations)];
        $emails = array_map(static fn(Node $customer): string => $customer->string('email'), self::all(Kind::Customer));
        $pictures = array_map(static fn(Node $product): ?string => $product->optionalString('originalImageUrl'), array_slice($products, 3));

        self::assertSame($skus, array_values(array_unique($skus)));
        self::assertSame($emails, array_values(array_unique($emails)));
        self::assertCount(self::PRODUCTS, array_unique($pictures));
    }

    public function testOrdersAreForCopiedCustomersAndProducts(): void
    {
        $products = [];
        foreach (self::all(Kind::Product) as $product) {
            $products[$product->id()] = array_map(static fn(Node $variation): int => $variation->int('id'), $product->list('combinations'));
        }
        $customers = array_map(static fn(Node $customer): string => $customer->id(), self::all(Kind::Customer));

        foreach (array_slice(self::all(Kind::Order), 2) as $order) {
            self::assertContains('gid://ecwid/Customer/' . $order->int('customerId'), $customers);
            [$simple, $varied] = $order->list('items');
            self::assertSame([], $products['gid://ecwid/Product/' . $simple->int('productId')]);
            self::assertContains($varied->int('combinationId'), $products['gid://ecwid/Product/' . $varied->int('productId')]);
        }
    }

    public function testTheRestOfTheStoreIsTheRecordedOne(): void
    {
        $url = 'https://app.ecwid.test/api/v3/7400100/categories';

        self::assertSame((new FixtureResponder('ecwid', 'v1'))->respond('GET', $url, '')->body, LargeShop::described("2 1 0\n")->respond('GET', $url, '')->body);
    }

    public function testRefusesASizeItCannotMake(): void
    {
        $this->expectException(RuntimeException::class);

        LargeShop::described('many');
    }

    /** @return list<Node> */
    private static function all(Kind $kind): array
    {
        $shop = LargeShop::described(implode(' ', [self::PRODUCTS, self::CUSTOMERS, self::ORDERS]));
        $reader = EcwidReader::connect('https://app.ecwid.test', '7400100', 'token', new ScriptedTransport($shop), new RecordingSleeper());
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
