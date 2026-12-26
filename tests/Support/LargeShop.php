<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use IdempotentImporter\Http\HttpResponse;
use RuntimeException;

/**
 * An Ecwid store of any size, for measuring what a large import costs: the recorded v1 store followed by copies of
 * its products (a simple one and one with variations, in turn), its first customer and its first order, each with
 * ids, SKUs, addresses and pictures of its own. An order is placed by a copied customer for a copied product of
 * each sort. Lists are cut into pages as Ecwid does; every other request is answered from the recorded store.
 */
final class LargeShop implements Responder
{
    /** Copies are numbered from here, clear of the recorded ids. */
    public const FIRST_ID = 1_000_000;
    private const DEFAULT_LIMIT = 100;
    private const STATE = 'v1';
    private const SOURCE = 'ecwid';
    private const LIST_PATH = '#^/api/v3/\d+/(products|customers|orders)$#';
    /** A copy's variations are numbered `<product id><position>`. */
    private const VARIATIONS_PER_ID = 10;

    private readonly FixtureResponder $recorded;

    public function __construct(private readonly int $products, private readonly int $customers, private readonly int $orders)
    {
        if ($products < 2 || $customers < 1 || $orders < 0) {
            throw new RuntimeException('A large shop needs at least two products and one customer.');
        }
        $this->recorded = new FixtureResponder(self::SOURCE, self::STATE);
    }

    /** A shop described as `<products> <customers> <orders>`, the copies of each. */
    public static function described(string $counts): self
    {
        if (preg_match('/^(\d+) (\d+) (\d+)$/', trim($counts), $parts) !== 1) {
            throw new RuntimeException("Not '<products> <customers> <orders>': {$counts}");
        }

        return new self((int) $parts[1], (int) $parts[2], (int) $parts[3]);
    }

    public function respond(string $method, string $url, string $body): HttpResponse
    {
        $response = $this->recorded->respond($method, $url, $body);
        if ($method !== 'GET' || preg_match(self::LIST_PATH, (string) parse_url($url, PHP_URL_PATH), $parts) !== 1) {
            return $response;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        $recorded = is_array($page) ? self::rows($page['items'] ?? null) : [];
        $copies = match ($parts[1]) {
            'products' => $this->products,
            'customers' => $this->customers,
            default => $this->orders,
        };
        $offset = self::number($query, 'offset', 0);
        $limit = self::number($query, 'limit', self::DEFAULT_LIMIT);
        $total = count($recorded) + $copies;
        $items = [];
        for ($position = $offset; $position < min($offset + $limit, $total); ++$position) {
            $items[] = $recorded[$position] ?? match ($parts[1]) {
                'products' => self::product($recorded, $position - count($recorded)),
                'customers' => self::customer($recorded, $position - count($recorded)),
                default => $this->order($recorded, $position - count($recorded)),
            };
        }
        $answer = ['total' => $total, 'count' => count($items), 'offset' => $offset, 'limit' => $limit, 'items' => $items];

        return new HttpResponse($response->status, json_encode($answer, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function product(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $product = self::renamed($recorded[$index % 2], (string) $id);
        $variations = [];
        foreach (self::rows($product['combinations'] ?? null) as $position => $variation) {
            // A barcode belongs to one product only.
            $variations[] = [...$variation, 'id' => $id * self::VARIATIONS_PER_ID + $position, 'attributes' => []];
        }
        $attributes = array_filter(self::rows($product['attributes'] ?? null), static fn(array $attribute): bool => ($attribute['type'] ?? null) !== 'UPC');

        return [...$product, 'id' => $id, 'combinations' => $variations, 'attributes' => array_values($attributes)];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function customer(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $contact = ['contact' => self::email($id), 'type' => 'EMAIL', 'default' => true, 'orderBy' => 0, 'timestamp' => '2026-09-01 15:00:00 +0000'];

        return [...$recorded[0], 'id' => $id, 'email' => self::email($id), 'contacts' => [$contact]];
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private function order(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $customer = self::FIRST_ID + $index % $this->customers;
        $lines = [];
        foreach (self::rows($recorded[0]['items'] ?? null) as $position => $line) {
            // The recorded order has a line for the simple product, then one for a variation of the other.
            $product = ($index * 2 + $position) % ($this->products - $this->products % 2);
            $line = [...self::renamed($line, (string) (self::FIRST_ID + $product)), 'id' => $id * self::VARIATIONS_PER_ID + $position, 'productId' => self::FIRST_ID + $product];
            if (isset($line['combinationId'])) {
                $line['combinationId'] = (self::FIRST_ID + $product) * self::VARIATIONS_PER_ID;
            }
            $lines[] = $line;
        }

        return [
            ...$recorded[0],
            'id' => "CW-{$id}",
            'internalId' => $id,
            'externalTransactionId' => "ch_large_{$id}",
            'customerId' => $customer,
            'email' => self::email($customer),
            'items' => $lines,
        ];
    }

    private static function email(int $customer): string
    {
        return "customer-{$customer}@example.com";
    }

    /**
     * An object whose SKUs, pictures and addresses end in a copy's number.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function renamed(array $data, string $number): array
    {
        foreach ($data as $name => $value) {
            if (is_array($value)) {
                $data[$name] = self::renamed($value, $number);
            } elseif (is_string($value) && str_ends_with($value, '.png')) {
                $data[$name] = substr($value, 0, -strlen('.png')) . "-{$number}.png";
            } elseif (is_string($value) && $value !== '' && in_array($name, ['sku', 'url', 'autogeneratedSlug'], true)) {
                $data[$name] = "{$value}-{$number}";
            }
        }

        return $data;
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /** @param array<array-key, mixed> $query */
    private static function number(array $query, string $name, int $default): int
    {
        $value = $query[$name] ?? null;

        return is_string($value) && ctype_digit($value) ? (int) $value : $default;
    }
}
