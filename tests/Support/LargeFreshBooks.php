<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use IdempotentImporter\Http\HttpResponse;
use IdempotentImporter\Support\Read;
use RuntimeException;

/**
 * A FreshBooks business of any size, as LargeShop is an Ecwid store of any size: its reader keeps every client and
 * payment for as long as a run takes, which a small business doesn't show. The recorded v1 business is followed by
 * copies of its items, clients and invoices, each in turn, with ids, names, SKUs and addresses of their own. An invoice
 * is to a copied client and for copied items, and has as many payments of its own as the recorded one. Lists are cut
 * into pages as FreshBooks does; everything else is answered from the recorded business.
 */
final class LargeFreshBooks implements Responder
{
    /** Copies are numbered from here, clear of the recorded ids. */
    public const FIRST_ID = 1_000_000;
    private const LISTS = '#^/accounting/account/[^/]+/(?:items/(items)|users/(clients)|invoices/(invoices)|payments/(payments))$#D';
    private const DELETED = 1;
    private const DEFAULT_PER_PAGE = 15;

    private readonly FixtureResponder $recorded;

    public function __construct(private readonly int $items, private readonly int $clients, private readonly int $invoices)
    {
        $this->recorded = new FixtureResponder('freshbooks', 'v1');
    }

    /** A business described as `<items> <clients> <invoices>`, the copies of each. */
    public static function described(string $counts): self
    {
        if (preg_match('/^(\d+) (\d+) (\d+)$/', trim($counts), $parts) !== 1 || (int) $parts[1] < 2 || (int) $parts[2] < 1) {
            throw new RuntimeException("Not '<items, at least 2> <clients, at least 1> <invoices>': {$counts}");
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function respond(string $method, string $url, string $body): HttpResponse
    {
        if ($method !== 'GET' || preg_match(self::LISTS, (string) parse_url($url, PHP_URL_PATH), $parts) !== 1) {
            return $this->recorded->respond($method, $url, $body);
        }
        $list = $parts[count($parts) - 1];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = max(1, Read::int($query['page'] ?? null));
        $perPage = Read::int($query['per_page'] ?? self::DEFAULT_PER_PAGE);
        $recorded = $this->records($url, $list);
        $payments = $list === 'payments' ? $this->payments($recorded, array_column($this->records($url, 'invoices'), 'id')) : [];
        $copies = match ($list) {
            'items' => $this->items,
            'clients' => $this->clients,
            'invoices' => $this->invoices,
            default => count($payments),
        };
        $names = $list === 'items' || $list === 'invoices' ? array_column(self::live($this->records($url, 'items')), 'name') : [];
        $total = count($recorded) + $copies;
        $records = [];
        for ($position = ($page - 1) * $perPage; $position < min($page * $perPage, $total); ++$position) {
            $index = $position - count($recorded);
            $records[] = $recorded[$position] ?? match ($list) {
                'items' => self::item(self::live($recorded), $index),
                'clients' => self::client($recorded, $index),
                'invoices' => $this->invoice($recorded, $index, $names),
                default => $payments[$index],
            };
        }
        $result = [$list => $records, 'page' => $page, 'pages' => (int) ceil($total / $perPage), 'per_page' => $perPage, 'total' => $total];

        return new HttpResponse(200, json_encode(['response' => ['result' => $result]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return list<array<array-key, mixed>> every recorded one */
    private function records(string $url, string $list): array
    {
        $path = match ($list) {
            'items' => 'items/items',
            'clients' => 'users/clients',
            'invoices' => 'invoices/invoices',
            default => 'payments/payments',
        };
        $all = preg_replace('#(/accounting/account/[^/]+/).*$#', '$1', $url) . $path . ($list === 'invoices' ? '?include%5B%5D=lines' : '');
        $answer = Read::array(json_decode($this->recorded->respond('GET', $all, '')->body, true, 512, JSON_THROW_ON_ERROR));
        $records = Read::arrays(Read::array(Read::array($answer['response'] ?? null)['result'] ?? null)[$list] ?? null);
        if ($records === []) {
            throw new RuntimeException("The recorded business has no {$list}.");
        }

        return $records;
    }

    /**
     * @param list<array<array-key, mixed>> $records
     *
     * @return list<array<array-key, mixed>>
     */
    private static function live(array $records): array
    {
        return array_values(array_filter($records, static fn(array $record): bool => ($record['vis_state'] ?? null) !== self::DELETED));
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function item(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $item = $recorded[$index % count($recorded)];
        foreach (['name', 'sku'] as $name) {
            if (is_string($item[$name] ?? null)) {
                $item[$name] .= "-{$id}";
            }
        }

        return [...$item, 'id' => $id, 'itemid' => $id];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function client(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $client = $recorded[$index % count($recorded)];
        if (is_string($client['organization'] ?? null)) { // the clients of one round share theirs, as the recorded ones do
            $client['organization'] .= ' ' . (self::FIRST_ID + intdiv($index, count($recorded)));
        }
        if (is_string($client['email'] ?? null)) { // a client may have none
            $client['email'] = "customer-{$id}@example.com";
        }

        return [...$client, 'id' => $id, 'userid' => $id];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     * @param list<mixed> $names what the recorded items are called: an invoice's line names its item, without an id
     *
     * @return array<array-key, mixed>
     */
    private function invoice(array $recorded, int $index, array $names): array
    {
        $id = self::FIRST_ID + $index;
        $round = $index % intdiv($this->items, count($names));
        $invoice = $recorded[$index % count($recorded)];
        $lines = [];
        foreach (Read::arrays($invoice['lines'] ?? null) as $line) {
            $sort = array_search($line['name'] ?? null, $names, true);
            if (is_int($sort) && is_string($line['name'] ?? null)) {
                $line['name'] .= '-' . (self::FIRST_ID + $round * count($names) + $sort);
            }
            $lines[] = $line;
        }

        return [...$invoice, 'id' => $id, 'invoiceid' => $id, 'invoice_number' => "L-{$id}", 'customerid' => $this->clientOf($index), 'lines' => $lines];
    }

    /**
     * The payments of the invoices' copies: as many for each as the recorded one has.
     *
     * @param list<array<array-key, mixed>> $recorded
     * @param list<mixed> $invoices the recorded invoices' ids
     *
     * @return list<array<array-key, mixed>>
     */
    private function payments(array $recorded, array $invoices): array
    {
        $payments = [];
        for ($index = 0; $index < $this->invoices; ++$index) {
            foreach ($recorded as $payment) {
                if (($payment['invoiceid'] ?? null) === $invoices[$index % count($invoices)]) {
                    $id = self::FIRST_ID + count($payments);
                    $payments[] = [...$payment, 'id' => $id, 'logid' => $id, 'invoiceid' => self::FIRST_ID + $index, 'clientid' => $this->clientOf($index)];
                }
            }
        }

        return $payments;
    }

    private function clientOf(int $invoice): int
    {
        return self::FIRST_ID + $invoice % $this->clients;
    }
}
