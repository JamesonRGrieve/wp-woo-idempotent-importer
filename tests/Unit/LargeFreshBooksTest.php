<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\FreshBooks\FreshBooksReader;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\OAuth2\BearerAuthorizer;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\LargeFreshBooks;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The generated business the memory measurement imports: it must read like a real one, page by page. */
final class LargeFreshBooksTest extends TestCase
{
    private const ITEMS = 150;
    private const CLIENTS = 201;
    private const INVOICES = 230;

    public function testEveryCopyIsReadOnceBehindTheRecordedBusiness(): void
    {
        foreach ([[Kind::Product, 3 + self::ITEMS], [Kind::Customer, 3 + self::CLIENTS], [Kind::Order, 2 + self::INVOICES]] as [$kind, $expected]) {
            $gids = array_map(static fn(Node $node): string => $node->id(), self::all($kind));

            self::assertCount($expected, $gids, $kind->value);
            self::assertCount($expected, array_unique($gids), $kind->value);
        }
    }

    public function testCopiesShareNoNameSkuOrEmail(): void
    {
        $products = self::all(Kind::Product);

        foreach ([[$products, 'name', 100], [$products, 'sku', 70], [self::all(Kind::Customer), 'email', 130]] as [$nodes, $field, $least]) {
            $values = array_filter(array_map(static fn(Node $node): ?string => $node->optionalString($field), $nodes));

            self::assertGreaterThan($least, count($values), $field);
            self::assertSame($values, array_unique($values), $field);
        }
    }

    public function testInvoicesAreForCopiedClientsAndItemsAndHaveTheirPayments(): void
    {
        $names = array_map(static fn(Node $product): string => $product->string('name'), self::all(Kind::Product));
        $payments = [];

        foreach (array_slice(self::all(Kind::Order), 2) as $index => $invoice) {
            self::assertSame($invoice->int('customerid'), $invoice->requiredChild('client')->int('id'));
            $item = $invoice->list('lines')[0]->string('name');
            self::assertStringStartsWith('Kiln wash, 1 kg-', $item);
            self::assertContains($item, $names);
            self::assertCount($index % 2 === 0 ? 2 : 0, $invoice->list('payments'));
            $payments = [...$payments, ...array_map(static fn(Node $payment): int => $payment->int('id'), $invoice->list('payments'))];
        }
        self::assertCount(self::INVOICES, array_unique($payments));
    }

    public function testTheRestOfTheBusinessIsTheRecordedOne(): void
    {
        $url = 'https://api.freshbooks.test/comments/business/7001001/services';

        self::assertSame((new FixtureResponder('freshbooks', 'v1'))->respond('GET', $url, '')->body, LargeFreshBooks::described("2 1 0\n")->respond('GET', $url, '')->body);
    }

    public function testRefusesASizeItCannotMake(): void
    {
        $this->expectException(RuntimeException::class);

        LargeFreshBooks::described('1 1 1');
    }

    /** @return list<Node> */
    private static function all(Kind $kind): array
    {
        $business = LargeFreshBooks::described(implode(' ', [self::ITEMS, self::CLIENTS, self::INVOICES]));
        $reader = FreshBooksReader::connect('https://api.freshbooks.test', BearerAuthorizer::token('t', 'FreshBooks'), new ScriptedTransport($business), new RecordingSleeper(), 'fbAcc1');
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
