<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Ecwid\EcwidReader;
use IdempotentImporter\Source\Ecwid\Mapping\Fields;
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

    public function testCopiesShareNoSkuBarcodePictureOrEmail(): void
    {
        $products = self::all(Kind::Product);
        $skus = array_filter(array_map(static fn(Node $product): ?string => $product->optionalString('sku'), $products));
        $variations = array_merge(...array_map(static fn(Node $product): array => $product->list('combinations'), $products));
        $skus = [...$skus, ...array_map(static fn(Node $variation): string => $variation->string('sku'), $variations)];
        $emails = array_map(static fn(Node $customer): string => $customer->string('email'), self::all(Kind::Customer));
        // Two of the three recorded products have a picture, and a barcode of the product or of one variation.
        $pictures = array_filter(array_map(static fn(Node $product): ?string => $product->optionalString('originalImageUrl'), $products));
        $barcodes = array_filter(array_map(static fn(Node $sold): ?string => Fields::attribute($sold, 'UPC'), [...$products, ...$variations]));
        $withOne = 2 * (1 + intdiv(self::PRODUCTS, 3));

        self::assertSame($skus, array_values(array_unique($skus)));
        self::assertSame($emails, array_values(array_unique($emails)));
        self::assertCount($withOne, $pictures);
        self::assertCount($withOne, array_unique($pictures));
        self::assertCount($withOne, $barcodes);
        self::assertCount($withOne, array_unique($barcodes));
        // The recorded store's two are made up; those of the copies must be ones a shop can use.
        $made = array_filter($barcodes, static fn(string $barcode): bool => str_starts_with($barcode, '2'));
        self::assertCount($withOne - 2, $made);
        foreach ($made as $barcode) {
            self::assertSame(0, array_sum(array_map(static fn(string $digit, int $position): int => (int) $digit * ($position % 2 === 0 ? 1 : 3), str_split($barcode), array_keys(str_split($barcode)))) % 10, $barcode);
        }
    }

    public function testTheCopiesAreAsVariedAsTheRecordedStore(): void
    {
        foreach ([[Kind::Product, 3], [Kind::Customer, 2], [Kind::Order, 2]] as [$kind, $recorded]) {
            $all = self::all($kind);
            foreach (range(0, $recorded - 1) as $sort) {
                $copy = $all[$recorded + $sort];
                self::assertSame(array_keys($all[$sort]->raw()), array_keys($copy->raw()), $kind->value);
                foreach (['attributes', 'combinations', 'contacts', 'items'] as $list) {
                    self::assertCount(count($all[$sort]->list($list)), $copy->list($list), "{$kind->value} {$list}");
                }
            }
        }
    }

    public function testOrdersAreForCopiedCustomersAndProducts(): void
    {
        $products = [];
        foreach (self::all(Kind::Product) as $product) {
            $products[$product->id()] = array_map(static fn(Node $variation): int => $variation->int('id'), $product->list('combinations'));
        }
        $customers = array_map(static fn(Node $customer): string => $customer->id(), self::all(Kind::Customer));

        $emails = array_map(static fn(Node $customer): string => $customer->string('email'), self::all(Kind::Customer));

        foreach (array_slice(self::all(Kind::Order), 2) as $order) {
            self::assertContains($order->string('email'), $emails);
            if (array_key_exists('customerId', $order->raw())) {
                self::assertContains('gid://ecwid/Customer/' . $order->int('customerId'), $customers);
            }
            [$simple] = $order->list('items');
            self::assertSame([], $products['gid://ecwid/Product/' . $simple->int('productId')]);
            foreach (array_slice($order->list('items'), 1) as $varied) {
                self::assertContains($varied->int('combinationId'), $products['gid://ecwid/Product/' . $varied->int('productId')]);
            }
        }
    }

    public function testTheRestOfTheStoreIsTheRecordedOne(): void
    {
        $url = 'https://app.ecwid.test/api/v3/7400100/categories';

        self::assertSame((new FixtureResponder('ecwid', 'v1'))->respond('GET', $url, '')->body, LargeShop::described("3 1 0\n")->respond('GET', $url, '')->body);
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
