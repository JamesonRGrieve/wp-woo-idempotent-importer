<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace IdempotentImporter\Tests\Support;

use IdempotentImporter\Http\HttpResponse;
use RuntimeException;

/**
 * An Ecwid store of any size, for measuring what a large import costs: the recorded v1 store followed by copies of
 * its products, customers and orders, each in turn, with ids, SKUs, barcodes, addresses and pictures of their own. An
 * order is placed by a copied customer, or by a guest with their address where the recorded one is, for copies of the
 * products that the recorded order is for. Lists are cut into pages as Ecwid does; every other request is answered from
 * the recorded store.
 */
final class LargeShop implements Responder
{
    /** Copies are numbered from here, clear of the recorded ids. */
    public const FIRST_ID = 1_000_000;
    private const DEFAULT_LIMIT = 100;
    private const STATE = 'v1';
    private const SOURCE = 'ecwid';
    private const LIST_PATH = '#^/api/v3/\d+/(products|customers|orders)$#';
    private const RECORDED_PRODUCTS = 3;
    private const EMAIL = 'EMAIL';
    private const UPC = 'UPC';
    /** A copy's variations are numbered `<product id><position>`. */
    private const VARIATIONS_PER_ID = 10;

    private readonly FixtureResponder $recorded;

    public function __construct(private readonly int $products, private readonly int $customers, private readonly int $orders)
    {
        if ($products < self::RECORDED_PRODUCTS || $customers < 1 || $orders < 0) {
            throw new RuntimeException('A large shop needs at least three products and one customer.');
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
                default => $this->order($recorded, $position - count($recorded), $this->recordedProducts($url)),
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
        $product = self::renamed($recorded[$index % count($recorded)], (string) $id);
        $variations = [];
        foreach (self::rows($product['combinations'] ?? null) as $position => $variation) {
            $number = $id * self::VARIATIONS_PER_ID + $position;
            $variations[] = [...$variation, 'id' => $number, 'attributes' => self::attributes($variation, $number)];
        }

        return [...$product, 'id' => $id, 'combinations' => $variations, 'attributes' => self::attributes($product, $id)];
    }

    /**
     * The attributes of a product or variation, with a barcode of its own where it has one: a shop has each only once.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     */
    private static function attributes(array $data, int $number): array
    {
        $attributes = [];
        foreach (self::rows($data['attributes'] ?? null) as $attribute) {
            if (($attribute['type'] ?? null) === self::UPC) {
                $barcode = self::barcode($number);
                $attribute = [...$attribute, 'value' => $barcode, 'valueTranslated' => ['en' => $barcode]];
            }
            $attributes[] = $attribute;
        }

        return $attributes;
    }

    /** An EAN-13 of the range that shops may number themselves (it begins with 2). */
    private static function barcode(int $number): string
    {
        $digits = '2' . str_pad((string) $number, 11, '0', STR_PAD_LEFT);
        $sum = 0;
        foreach (str_split($digits) as $position => $digit) {
            $sum += (int) $digit * ($position % 2 === 0 ? 1 : 3);
        }

        return $digits . (10 - $sum % 10) % 10;
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     *
     * @return array<array-key, mixed>
     */
    private static function customer(array $recorded, int $index): array
    {
        $id = self::FIRST_ID + $index;
        $customer = $recorded[$index % count($recorded)];
        $contacts = [];
        foreach (self::rows($customer['contacts'] ?? null) as $contact) {
            $contacts[] = ($contact['type'] ?? null) === self::EMAIL ? [...$contact, 'contact' => self::email($id)] : $contact;
        }

        return [...$customer, 'id' => $id, 'email' => self::email($id), 'contacts' => $contacts];
    }

    /**
     * The recorded products, which the copies follow in turn.
     *
     * @return list<array<array-key, mixed>>
     */
    private function recordedProducts(string $url): array
    {
        $page = json_decode($this->recorded->respond('GET', (string) preg_replace('#/orders(\?.*)?$#', '/products?cleanUrls=true', $url), '')->body, true, 512, JSON_THROW_ON_ERROR);
        $products = is_array($page) ? self::rows($page['items'] ?? null) : [];
        if (count($products) !== self::RECORDED_PRODUCTS) {
            throw new RuntimeException('The recorded store does not have ' . self::RECORDED_PRODUCTS . ' products.');
        }

        return $products;
    }

    /**
     * @param list<array<array-key, mixed>> $recorded
     * @param list<array<array-key, mixed>> $products
     *
     * @return array<array-key, mixed>
     */
    private function order(array $recorded, int $index, array $products): array
    {
        $id = self::FIRST_ID + $index;
        $customer = self::FIRST_ID + $index % $this->customers;
        $order = $recorded[$index % count($recorded)];
        $round = $index % intdiv($this->products, self::RECORDED_PRODUCTS);
        $lines = [];
        foreach (self::rows($order['items'] ?? null) as $position => $line) {
            $sort = array_search($line['productId'] ?? null, array_column($products, 'id'), true);
            if ($sort === false) {
                throw new RuntimeException('A recorded order is for a product that the recorded store does not have.');
            }
            $product = self::FIRST_ID + $round * self::RECORDED_PRODUCTS + $sort;
            $line = [...self::renamed($line, (string) $product), 'id' => $id * self::VARIATIONS_PER_ID + $position, 'productId' => $product];
            if (isset($line['combinationId'])) {
                $variation = array_search($line['combinationId'], array_column(self::rows($products[$sort]['combinations'] ?? null), 'id'), true);
                $line['combinationId'] = $product * self::VARIATIONS_PER_ID + (int) $variation;
            }
            $lines[] = $line;
        }
        if (isset($order['externalTransactionId'])) {
            $order['externalTransactionId'] = "ch_large_{$id}";
        }
        if (isset($order['customerId'])) { // a guest's order has none
            $order['customerId'] = $customer;
        }

        return [
            ...$order,
            'id' => "CW-{$id}",
            'internalId' => $id,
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
