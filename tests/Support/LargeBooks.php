<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use IdempotentImporter\Http\HttpResponse;
use IdempotentImporter\Support\Read;
use RuntimeException;

/**
 * A QuickBooks Online company of any size, as LargeShop is an Ecwid store of any size: its reader keeps every item,
 * customer and payment for as long as a run takes, which a small company doesn't show. The recorded v1 company is
 * followed by copies of its items, customers and invoices, each in turn, with ids, names, SKUs and addresses of their
 * own. An invoice is to a copied customer and for copied items, and where the recorded one is paid it has a payment of
 * its own. Queries are cut into pages as Intuit does; everything else is answered from the recorded company.
 */
final class LargeBooks implements Responder
{
    /** Copies are numbered from here, clear of the recorded ids. */
    public const FIRST_ID = 1_000_000;
    private const QUERY = '/^SELECT \* FROM (Item|Customer|Invoice|Payment)\b(.* STARTPOSITION )(\d+) MAXRESULTS (\d+)$/D';
    private const RECORDED_PAGE = '1 MAXRESULTS 1000';
    private const CATEGORY = 'Category';
    /** What names an item, in an invoice's lines and a group's. */
    private const ITEM_REFERENCES = ['ItemRef', 'GroupItemRef'];

    private readonly FixtureResponder $recorded;

    public function __construct(private readonly int $items, private readonly int $customers, private readonly int $invoices)
    {
        $this->recorded = new FixtureResponder('quickbooks_online', 'v1');
    }

    /** A company described as `<items> <customers> <invoices>`, the copies of each. */
    public static function described(string $counts): self
    {
        if (preg_match('/^(\d+) (\d+) (\d+)$/', trim($counts), $parts) !== 1 || (int) $parts[1] < 4 || (int) $parts[2] < 1) {
            throw new RuntimeException("Not '<items, at least 4> <customers, at least 1> <invoices>': {$counts}");
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function respond(string $method, string $url, string $body): HttpResponse
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $sent);
        $query = $sent['query'] ?? null;
        if (!is_string($query) || preg_match(self::QUERY, $query, $parts) !== 1) {
            return $this->recorded->respond($method, $url, $body);
        }
        [, $entity, $order, $start, $most] = $parts;
        $recorded = $this->records($method, $url, $entity, $order);
        $copied = $entity === 'Item' ? self::sold($recorded) : $recorded;
        $items = $entity === 'Invoice' ? array_column(self::sold($this->records($method, $url, 'Item', ' WHERE Active IN (true, false)' . $order)), 'Id') : array_column($copied, 'Id');
        $paid = $entity === 'Payment' ? $this->paid($recorded, $this->records($method, $url, 'Invoice', $order)) : [];
        $copies = match ($entity) {
            'Item' => $this->items,
            'Customer' => $this->customers,
            'Invoice' => $this->invoices,
            default => count($paid),
        };
        $page = [];
        for ($position = (int) $start - 1; $position < min((int) $start - 1 + (int) $most, count($recorded) + $copies); ++$position) {
            $index = $position - count($recorded);
            $page[] = $recorded[$position] ?? match ($entity) {
                'Item' => self::item($copied, $index, $items),
                'Customer' => self::customer($copied, $index),
                'Invoice' => $this->invoice($copied, $index, $items),
                default => $this->payment(...[...$paid[$index], $index]),
            };
        }
        $answer = ['startPosition' => (int) $start, 'maxResults' => count($page), ...($page === [] ? [] : [$entity => $page])];

        return new HttpResponse(200, json_encode(['QueryResponse' => $answer], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return list<array<array-key, mixed>> every recorded one */
    private function records(string $method, string $url, string $entity, string $order): array
    {
        $all = strtok($url, '?') . '?' . http_build_query(['query' => "SELECT * FROM {$entity}{$order}" . self::RECORDED_PAGE, 'minorversion' => '75'], '', '&', PHP_QUERY_RFC3986);
        $answer = Read::array(json_decode($this->recorded->respond($method, $all, '')->body, true, 512, JSON_THROW_ON_ERROR));
        $records = Read::arrays(Read::array($answer['QueryResponse'] ?? null)[$entity] ?? null);
        if ($records === []) {
            throw new RuntimeException("The recorded company has no {$entity}.");
        }

        return $records;
    }

    /**
     * @param list<array<array-key, mixed>> $items
     *
     * @return list<array<array-key, mixed>> those that aren't categories
     */
    private static function sold(array $items): array
    {
        return array_values(array_filter($items, static fn(array $item): bool => ($item['Type'] ?? null) !== self::CATEGORY));
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     * @param list<mixed> $ids
     *
     * @return array<array-key, mixed>
     */
    private static function item(array $recorded, int $index, array $ids): array
    {
        $id = (string) (self::FIRST_ID + $index);
        $item = self::renumbered($recorded[$index % count($recorded)], $ids, intdiv($index, count($ids)));
        foreach (['Name', 'FullyQualifiedName', 'Sku'] as $name) {
            if (is_string($item[$name] ?? null)) {
                $item[$name] .= "-{$id}";
            }
        }

        return [...$item, 'Id' => $id];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function customer(array $recorded, int $index): array
    {
        $id = (string) (self::FIRST_ID + $index);
        $customer = $recorded[$index % count($recorded)];
        foreach (['CompanyName', 'DisplayName', 'PrintOnCheckName'] as $name) {
            if (is_string($customer[$name] ?? null)) {
                $customer[$name] .= " {$id}";
            }
        }
        if (isset($customer['PrimaryEmailAddr'])) { // a customer may have none
            $customer['PrimaryEmailAddr'] = ['Address' => "customer-{$id}@example.com"];
        }

        return [...$customer, 'Id' => $id];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     * @param list<mixed> $items the recorded items' ids
     *
     * @return array<array-key, mixed>
     */
    private function invoice(array $recorded, int $index, array $items): array
    {
        $id = (string) (self::FIRST_ID + $index);
        $invoice = self::renumbered($recorded[$index % count($recorded)], $items, $index % intdiv($this->items, count($items)));

        return [...$invoice, 'Id' => $id, 'DocNumber' => "L-{$id}", 'CustomerRef' => ['value' => (string) (self::FIRST_ID + $index % $this->customers)]];
    }

    /**
     * The invoices' copies that are paid: those of a recorded invoice that a recorded payment is for.
     *
     * @param list<array<array-key, mixed>> $payments
     * @param list<array<array-key, mixed>> $invoices
     *
     * @return list<array{array<array-key, mixed>, int}> the recorded payment and the copy's index
     */
    private function paid(array $payments, array $invoices): array
    {
        $by = [];
        foreach ($payments as $payment) {
            foreach (Read::arrays($payment['Line'] ?? null) as $line) {
                foreach (Read::arrays($line['LinkedTxn'] ?? null) as $linked) {
                    $sort = array_search($linked['TxnId'] ?? null, array_column($invoices, 'Id'), true);
                    if (is_int($sort)) {
                        $by[$sort] = $payment;
                    }
                }
            }
        }
        $paid = [];
        for ($index = 0; $index < $this->invoices; ++$index) {
            $payment = $by[$index % count($invoices)] ?? null;
            if ($payment !== null) {
                $paid[] = [$payment, $index];
            }
        }

        return $paid;
    }

    /**
     * @param array<array-key, mixed> $payment
     *
     * @return array<array-key, mixed>
     */
    private function payment(array $payment, int $invoice, int $index): array
    {
        $line = Read::arrays($payment['Line'] ?? null)[0] ?? [];

        return [
            ...$payment,
            'Id' => (string) (self::FIRST_ID + $index),
            'Line' => [[...$line, 'LinkedTxn' => [['TxnId' => (string) (self::FIRST_ID + $invoice), 'TxnType' => 'Invoice']]]],
            'CustomerRef' => ['value' => (string) (self::FIRST_ID + $invoice % $this->customers)],
        ];
    }

    /**
     * An object whose references to recorded items are to one round of their copies.
     *
     * @param array<array-key, mixed> $data
     * @param list<mixed> $items the recorded items' ids
     *
     * @return array<array-key, mixed>
     */
    private static function renumbered(array $data, array $items, int $round): array
    {
        foreach ($data as $name => $value) {
            if (!is_array($value)) {
                continue;
            }
            $sort = in_array($name, self::ITEM_REFERENCES, true) ? array_search($value['value'] ?? null, $items, true) : false;
            $data[$name] = is_int($sort)
                ? [...$value, 'value' => (string) (self::FIRST_ID + $round * count($items) + $sort)]
                : self::renumbered($value, $items, $round);
        }

        return $data;
    }
}
