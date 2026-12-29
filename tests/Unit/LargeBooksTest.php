<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Unit;

use IdempotentImporter\Model\Kind;
use IdempotentImporter\Source\Node;
use IdempotentImporter\Source\OAuth2\BearerAuthorizer;
use IdempotentImporter\Source\QuickBooksOnline\QuickBooksOnlineReader;
use IdempotentImporter\Tests\Support\FixtureResponder;
use IdempotentImporter\Tests\Support\LargeBooks;
use IdempotentImporter\Tests\Support\RecordingSleeper;
use IdempotentImporter\Tests\Support\ScriptedTransport;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** The generated company the memory measurement imports: it must read like a real one, page by page. */
final class LargeBooksTest extends TestCase
{
    private const ITEMS = 1101;
    private const CUSTOMERS = 1002;
    private const INVOICES = 1203;

    public function testEveryCopyIsReadOnceBehindTheRecordedCompany(): void
    {
        foreach ([[Kind::Product, 4 + self::ITEMS], [Kind::Customer, 3 + self::CUSTOMERS], [Kind::Order, 3 + self::INVOICES]] as [$kind, $expected]) {
            $gids = array_map(static fn(Node $node): string => $node->id(), self::all($kind));

            self::assertCount($expected, $gids, $kind->value);
            self::assertCount($expected, array_unique($gids), $kind->value);
        }
    }

    public function testCopiesShareNoNameSkuOrEmail(): void
    {
        $products = self::all(Kind::Product);
        $customers = self::all(Kind::Customer);

        foreach ([[$products, 'Name'], [$products, 'Sku'], [$customers, 'DisplayName'], [$customers, 'CompanyName']] as [$nodes, $field]) {
            $names = array_filter(array_map(static fn(Node $node): ?string => $node->optionalString($field), $nodes));

            self::assertGreaterThan(250, count($names), $field);
            self::assertSame($names, array_unique($names), $field);
        }
        $emails = array_filter(array_map(static fn(Node $customer): ?string => $customer->child('PrimaryEmailAddr')?->string('Address'), $customers));
        self::assertCount(2 + 2 * intdiv(self::CUSTOMERS, 3), $emails, 'one in three has none, as in the recorded company');
        self::assertSame($emails, array_unique($emails));
    }

    public function testInvoicesAreForCopiedCustomersAndItemsAndHalfArePaid(): void
    {
        $products = array_map(static fn(Node $product): string => $product->id(), self::all(Kind::Product));
        $copies = array_slice(self::all(Kind::Order), 2, self::INVOICES);
        $payments = [];

        foreach ($copies as $index => $invoice) {
            self::assertSame($invoice->requiredChild('CustomerRef')->string('value'), $invoice->requiredChild('customer')->string('Id'));
            $item = $invoice->list('Line')[0]->requiredChild('SalesItemLineDetail')->requiredChild('ItemRef')->string('value');
            self::assertGreaterThanOrEqual(LargeBooks::FIRST_ID, (int) $item);
            self::assertContains("gid://quickbooks_online/Item/{$item}", $products);
            self::assertCount($index % 2 === 0 ? 1 : 0, $invoice->list('payments'));
            $payments = [...$payments, ...array_map(static fn(Node $payment): string => $payment->string('Id'), $invoice->list('payments'))];
        }
        self::assertCount(intdiv(self::INVOICES + 1, 2), array_unique($payments));
    }

    public function testAGroupIsOfItemsOfItsOwnRound(): void
    {
        $groups = array_values(array_filter(self::all(Kind::Product), static fn(Node $product): bool => $product->string('Type') === 'Group'));
        $lines = $groups[2]->requiredChild('ItemGroupDetail')->list('ItemGroupLine');

        self::assertSame((string) (LargeBooks::FIRST_ID + 7), $groups[2]->string('Id'));
        self::assertSame(
            [(string) (LargeBooks::FIRST_ID + 4), (string) (LargeBooks::FIRST_ID + 5)],
            array_map(static fn(Node $line): string => $line->requiredChild('ItemRef')->string('value'), $lines),
        );
    }

    public function testTheRestOfTheCompanyIsTheRecordedOne(): void
    {
        $url = 'https://quickbooks.api.intuit.test/v3/company/9341453177/preferences?minorversion=75';

        self::assertSame((new FixtureResponder('quickbooks_online', 'v1'))->respond('GET', $url, '')->body, LargeBooks::described("4 1 0\n")->respond('GET', $url, '')->body);
    }

    public function testRefusesASizeItCannotMake(): void
    {
        $this->expectException(RuntimeException::class);

        LargeBooks::described('3 1 1');
    }

    /** @return list<Node> */
    private static function all(Kind $kind): array
    {
        $company = LargeBooks::described(implode(' ', [self::ITEMS, self::CUSTOMERS, self::INVOICES]));
        $reader = QuickBooksOnlineReader::connect('https://quickbooks.api.intuit.test', '9341453177', BearerAuthorizer::token('t', 'QuickBooks Online'), new ScriptedTransport($company), new RecordingSleeper());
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
